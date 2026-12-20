# Documentation

- [YAML configuration](#yaml-configuration)
- [Unmapped table selections](#unmapped-table-selections)
- [Anonymization](#anonymization)
- [Incremental dumps](#incremental-dumps)
- [Code-based dumps](#code-based-dumps)
- [Export formats](#export-formats)
- [Commands](#commands)
- [Checking for dependency cycles](#checking-for-dependency-cycles)
- [Behavior and limitations](#behavior-and-limitations)

## YAML configuration

The root configuration key is `vagabit_subset`. Configure a global output directory, then add named dumps. Each entity can be expressed as a class name or as a selection with inline `ids`, an `ids_file`, a custom `selector`, Doctrine repository `where` criteria, and an optional `limit`. Dumps may also select unmapped database tables or automatically include them.

```yaml
# config/packages/subset.yaml
vagabit_subset:
    # Opt in to loading anonymization profiles and per-dump YAML files from this directory.
    config_dir: '%kernel.project_dir%/config/subset'
    output_dir: '%kernel.project_dir%/var/subsets'
    options:
        header: simple
        deterministic_order: true
        strict: false
        disable_foreign_keys: true
        follow_many_to_many: owning
        max_records: 50000
        reset_sequences: false
        transaction: false
        dump_unmapped_columns: true
        insert_batch_size: 1
        autodiscovery: false
        autodiscovery_depth: 1 # null means unlimited reverse depth.
        autodiscovery_exclude: []
        include_unmapped_tables: false
        unmapped_tables_exclude: []
    dumps:
        orders:
            entity_manager: default
            options:
                autodiscovery: true
                autodiscovery_depth: 2
                autodiscovery_exclude: [App\Entity\AuditLog]
            entities:
                - class: App\Entity\PurchaseOrder
                  ids: [42, 43]
                  referencing:
                      - class: App\Entity\Payment
                        referenced: store.cashRegister
                        property: register
                        follow_association: true
                      - class: App\Entity\OrderLine
                - class: App\Entity\AuditRecord
                  ids_file: '%kernel.project_dir%/var/audit-ids.txt'
                - class: App\Entity\PurchaseOrder
                  selector: App\Dump\RecentOrderSelector
                  selector_options:
                      status: paid
                      limit: 25
                - class: App\Entity\Customer
                  where:
                      enabled: true
                  limit: 50
            tables:
                - doctrine_migration_versions
                - table: legacy_order_flags
                  linked: true
                - table: audit_trail
                  where: "created_at > '2024-01-01'"
                  limit: 1000
                - table: settings
                  ids: [{ scope: shop, name: locale }]
                  ids_file: '%kernel.project_dir%/var/settings-ids.csv'
        reference_data:
            output_file: '%kernel.project_dir%/var/subsets/reference.sql'
            entities:
                - App\Entity\Country
        migrations:
            tables:
                - doctrine_migration_versions
            options:
                include_unmapped_tables: true
                unmapped_tables_exclude: [messenger_messages]
```

`output_dir` may be configured globally or per dump. A dump can instead set `output_file`; it cannot set both `output_dir` and `output_file`. If a global directory and per-dump directory are both set, the dump directory wins. If no output destination is configured, dumping that dump fails with a clear error.

`ids` is a list of scalar identifiers for single-column IDs, or a list of associative ID maps for composite identifiers:

```yaml
entities:
    - class: App\Entity\LocalizedMessage
      ids:
          - { locale: en, messageKey: welcome }
```

`header` may be set globally or per dump to `none`, `simple`, or `rich`; it defaults to `simple`, preserving the existing SQL header. `none` removes the SQL dump's header comments, `simple` writes the existing metadata and warnings, and `rich` adds a UTC generation time, bundle/PHP versions, configuration hash, and record counts per table. This option affects SQL comments only; CSV files keep their normal column-name row. The CLI `--header` option overrides the configured mode for an export.

`deterministic_order` defaults to `true` globally and per dump. Records are canonically ordered by table and identifier after collection, while dependency ordering and foreign-key cycle handling are preserved. This can change statement ordering once when upgrading; use `deterministic_order: false` or `--no-deterministic` to retain discovery order. Seed queries with a `limit` are ordered by identifier regardless of this setting, ensuring the same rows are selected. The CLI override cannot be combined with `--delete`, `--summary`, `--list`, or `--check-cycles`.

`where` uses Doctrine repository criteria (entity field names, not SQL fragments). Selection filters (`where` and `limit`) apply only to seed entities; `referencing` entities are found by their owning to-one or many-to-many associations to those seeds and are included regardless of seed filters. Their dependencies are recursively included as usual. Each `referencing` entry has a `class` and may have a `referenced` dot-separated association path from the seed entity. When omitted, the referencing entity must point to the seed; when specified, it must point to the entity reached through that path. The optional `property` restricts the match to a path of associations on the referencing class: intermediate segments are joined, and the final segment must be an owning to-one or many-to-many association. Both `referenced` and `property` accept dot-separated mapped association paths. Class-name strings remain supported as shorthand for `{class: ...}`. Set `follow_association: true` on a referencing entry to include all of each matched entity's associations, including inverse and to-many associations; it defaults to `false`. Many-to-many links discovered this way are followed regardless of `follow_many_to_many`. The associated entities then receive normal dependency expansion, so this option can expand the dump significantly.

`follow_many_to_many` accepts `both`, `owning`, or `none`; the legacy booleans `true` and `false` remain supported as aliases for `both` and `none`. The default remains `both` for compatibility. `both` follows owning and inverse many-to-many collections and can expand the dump widely. `owning` follows many-to-many associations only from their owning side, retaining join rows for reachable owners while avoiding expansion from inverse-side seeds; it is the recommended setting when controlling dump growth. `none` omits many-to-many targets and join rows entirely. The setting can be provided globally or overridden per dump.

`autodiscovery` finds rows that reference selected records through owning to-one associations. It defaults to `false`; `autodiscovery_depth` defaults to `1`, and may be set to `null` for unlimited reverse traversal. Roots have reverse depth `0`; rows discovered through a reference have depth `d + 1`. Only roots and rows discovered backwards are expanded in reverse, while every included row still follows its owning dependencies normally. This avoids walking backwards from forward-reached dependencies such as a shared customer or address. Many-to-many reverse discovery is not included; use `follow_many_to_many` for those links.

`autodiscovery_exclude` is a list of entity class names that are never discovered backwards, including their subclasses. Excluded entities can still be included by an owning dependency from an already selected or discovered row. These options can be set globally or under an individual dump's `options`; the per-dump values override the global values. Explicit `referencing:` selections continue to work and are treated as reverse depth `1` when autodiscovery is enabled. `max_records` remains a safety cap for broad graphs.

`max_records` is an optional positive integer that caps the number of exported table records, including join-table rows, rows from inherited entities, and unmapped rows. It can be set globally or per dump; `null` (the default) means unlimited. If the limit is exceeded, collection aborts with the current record count and counts by table instead of silently truncating the graph.

`dump_unmapped_columns` defaults to `true` and may be configured globally or per dump, preserving the previous behavior. Columns not mapped by Doctrine are included in row inserts and generated schema statements; without matching table anonymization rules, their values may be exported unchanged. If this is a privacy concern, set `dump_unmapped_columns: false` globally or on the affected dump. Profile-based dumps validate unmapped columns when the option is enabled.

Directory-based configuration is opt-in: the default `config_dir` is `null`, so `config/subset` is not scanned unless you set `config_dir` to that directory. When enabled, YAML files in its `anonymization/` and `dumps/` subdirectories are loaded alongside simple configuration. Both sources can be used together, but a dump name must not be defined in both places. Directory loading requires the `symfony/yaml` runtime dependency.

`insert_batch_size` defaults to `1`, which writes one `INSERT` statement per row. Set it to a larger value (for example `500`), globally or per dump, to group consecutive rows of the same table and columns into multi-row `INSERT ... VALUES (...), (...)` statements. The dump gets smaller and imports much faster. Oracle always gets one row per statement, and SQL Server batches are capped at 1000 rows.

`ids_file` accepts a plain-text file (one ID per line), a JSON top-level array, or a CSV file with a header row. One-column CSV files yield scalar IDs; multi-column CSV files and JSON objects support composite IDs. Inline IDs, file IDs, and selector IDs are combined.

### Unmapped table selections

Use a string under a dump's `tables:` key to include every row from an unmapped table, or use a mapping with `table`, `ids`, `ids_file`, `where`, `limit`, and/or `linked`. A dump may contain only `tables:` and no `entities:`. `ids` accepts scalar values for a single-column primary key and maps of primary-key column names to values for composite keys; inline IDs and `ids_file` IDs are combined as a union.

`where` is a raw SQL predicate on the table and must come only from trusted configuration, never user input. `limit` applies to the selected rows. `linked: true` considers every database foreign key on the table; a list such as `linked: [purchase_orders]` considers only keys referencing those tables. Linked rows are included when at least one selected foreign-key value matches a record already in the subset. Inline and file IDs are unioned, then any `where`, `limit`, or `linked` condition further restricts the selection; without IDs, those conditions select from the whole table. An entry with none of these options selects the whole table.

```yaml
vagabit_subset:
    options:
        include_unmapped_tables: false
        unmapped_tables_exclude: []
    dumps:
        support_data:
            tables:
                - doctrine_migration_versions
                - table: legacy_order_flags
                  linked: [purchase_orders]
                - table: audit_trail
                  where: "created_at > '2024-01-01'"
                  limit: 1000
                - table: settings
                  ids: [{ scope: shop, name: locale }]
                  ids_file: '%kernel.project_dir%/var/settings-ids.csv'
```

Set `include_unmapped_tables: true` globally or per dump to include every table returned by DBAL schema introspection that has no ORM table metadata; empty tables naturally contribute no records. `unmapped_tables_exclude` prevents automatic inclusion by table name; tables explicitly configured under `tables:` take precedence over automatic inclusion and the exclusion list. Both options can be set globally or per dump, with per-dump values overriding global values. The DBAL schema-assets filter is respected, and ORM entity and many-to-many join tables are never treated as unmapped.

Explicit table names are validated before export: unknown tables, ORM-mapped tables, duplicate entries, IDs on tables without a primary key, and `linked` filters without a matching foreign key are errors. When an unmapped row's foreign key matches a collected record, the row is ordered after that record. Whole-table or `where` selections still emit rows whose foreign keys reference records outside the subset and add graph warnings; linked selection does not recursively expand into those outside records. `max_records` includes unmapped rows, and `--profile` reports a `collect.tables` phase.

Rows without a primary key are identified by a hash of their row values; identical duplicate rows collapse to one graph record. Deletion matches such rows by all columns, so identical database duplicates are removed together. Unmapped table values are exported as-is and are not covered by entity-field anonymization.

All ID file formats accept ignored `#` comments, which is useful for annotating long ID lists:

- Plain text: blank lines and lines beginning with `#` are ignored, and a trailing comment after whitespace (`1001 # first order`) is stripped. A `#` inside an ID (`ref#7`) is kept.
- JSON: lines whose first non-blank character is `#` are ignored.
- CSV: rows whose first cell begins with `#` are ignored, including comment rows before the header. A quoted value such as `"#tag"` in a later column is kept.

```text
# Orders requested by the support team
1001 # first order
1002
```

Selectors implement `Vagabit\SubsetBundle\Selection\IdSelectorInterface` and receive the entity manager, entity class, and `selector_options`; they return an iterable of scalar IDs or composite identifier maps. Set `selector` to a registered service ID or to a selector class with a no-argument constructor. Selector services are autoconfigured by the bundle.

For example, a selector can return IDs using any application-specific criteria:

```php
use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Selection\IdSelectorInterface;

final class RecentOrderSelector implements IdSelectorInterface
{
    public function selectIds(EntityManagerInterface $entityManager, string $entityClass, array $options = []): iterable
    {
        // Replace this with the application's query or business rules.
        return $options['ids'] ?? [];
    }
}
```

## Anonymization

Anonymization rules can be configured globally and overridden for an individual dump. The `entities` map uses Doctrine entity class names as keys and mapped field names as values. A `default_strategy` is used for listed fields with no indicated strategy, such as an empty rule (`email: {}`) or a bare field name in a list; fields not listed are left unchanged. Setting a field rule to `null` explicitly applies the `null` strategy. A dump's `anonymization` section merges over the global section by entity and field.

<p align="center">
  <img src="images/anonymization.svg" alt="Example customer fields transformed by configured anonymization rules before export" width="100%">
</p>

```yaml
vagabit_subset:
    anonymization:
        secret: '%env(SUBSET_HMAC_SECRET)%'
        default_strategy:
            strategy: fixed
            value: '[redacted]'
        entities:
            App\Entity\User:
                email: {} # Uses the global default strategy.
                middleName: null # Writes NULL instead of using the default strategy.
                displayName:
                    strategy: template
                    template: 'user-{key}-{email}'
                phone:
                    strategy: hmac
                    length: 20
                name:
                    strategy: custom
                    anonymizer: App\Anonymization\NameAnonymizer
                    options:
                        replacement: '[private]'
            App\Entity\Address:
                street:
                    strategy: field
                    field: country.name
    dumps:
        public_users:
            entities:
                - App\Entity\User
            anonymization:
                entities:
                    App\Entity\User:
                        email:
                            strategy: custom
                            anonymizer: app.email_anonymizer
                            options:
                                replacement: '[private]'
```

Supported strategies are `fixed` (a replacement string in `value`), `field` (copy a scalar from `field`, optionally through a dotted to-one association path), `template` (substitute `{key}` or mapped field paths such as `{email}` and `{address.street}`), `null`, `hmac` (keyed HMAC of the original database value, using `secret` and optionally `algorithm` / `length`), and `custom`. A custom rule uses `anonymizer` to name a registered service ID or a no-argument class implementing `FieldAnonymizerInterface`; `options` is passed to the anonymizer. The `strategy: custom` line may be omitted when `anonymizer` is present. Custom anonymizer services are autoconfigured. HMAC `length` truncates the hexadecimal output; null source values remain null. Per-dump `secret` and `default_strategy` values override their global counterparts. Identifier fields cannot be anonymized, and configured fields must be mapped by Doctrine. The transform is applied to exported rows only; it does not update the source database.

### Reviewed profiles and validation

Profiles classify every mapped field as an anonymization rule, `keep: true`, or `rule: ~` (not yet reviewed). A bare `field: ~` is not a review marker in the legacy format; it means the `null` strategy, so profile files require the explicit `rule: ~` form. Identifier and owning foreign-key fields are implicitly kept. Profile fields marked `keep` or `rule: ~`, and fields missing from the profile, override matching global anonymization rules so those values stay in clear; non-strict exports print the validation report as a warning. A strict dump fails before collection when any validation issue exists.

The original `vagabit_subset.anonymization` and dump-level array configuration remains supported. Define profiles inline under `anonymization_profiles`, or set `config_dir` and split them into files under that directory's `anonymization/` subdirectory:

```yaml
# config/subset/anonymization/gdpr/Customer.yaml
entity: App\Entity\Customer
fields:
  id: { type: integer, keep: true }
  email: { type: string, strategy: hmac, length: 16 }
  status: { type: string, keep: true }
  phone: { type: string, rule: ~ }
```

Each profile entity file lists its entity class and field map. Fields require a Doctrine type and exactly one classification. A profile may also define unmapped database-column rules in `config/subset/anonymization/<profile>/tables.yaml`:

```yaml
tables:
  legacy_customer_data:
    legacy_email: { type: string, strategy: hmac, length: 16 }
    source: { type: string, keep: true }
    notes: { type: text, rule: ~ }
```

The same profile may be declared inline in `config/packages/subset.yaml`:

```yaml
vagabit_subset:
    anonymization_profiles:
        gdpr:
            secret: '%env(SUBSET_HMAC_SECRET)%'
            entities:
                App\Entity\Customer:
                    id: { type: integer, keep: true }
                    email: { type: string, strategy: hmac, length: 16 }
                    phone: { type: string, rule: ~ }
            tables:
                legacy_customer_data:
                    source: { type: string, keep: true }
```

Directory mode also accepts one dump file per name at `<config_dir>/dumps/<dump>.yaml`, using the same keys as an inline dump. Defining the same dump name in both places is an error. Repeated `entity:` values within one profile are also rejected, regardless of file path.

Table rules support `fixed`, `null`, `hmac`, `keep: true`, and `rule: ~`; entity-only strategies such as `field`, `template`, and `custom` are not available without an entity context. When unmapped-column dumping is enabled, schema validation also flags `NOT NULL` columns without a database default. Rows from fully unmapped tables selected through `include_unmapped_tables` are not anonymized or validated by profiles.

Bind a dump to a profile by name. `anonymization: none` explicitly disables all rules and requires an explicit plain-export opt-in:

```yaml
vagabit_subset:
    options:
        strict: true # Optional globally; may also be set per dump.
    dumps:
        public_customers:
            entities: [App\Entity\Customer]
            anonymization: gdpr
        local_fixture:
            entities: [App\Entity\Customer]
            anonymization: none
            allow_plain: true
```

The precedence is dump `anonymization_overrides` > selected profile > global `anonymization`; profiles do not inherit from one another. A dump without an `anonymization` key retains legacy behavior. Plain exports print a warning and are refused unless `allow_plain: true` is set on that dump or `--allow-plain` is passed. The plain guard applies to exports, not `--summary`, `--dry-run`, or delete mode.

Validation issues are grouped by entity and identify the profile file: `+` new field/column, `~` changed type, `-` no longer mapped, `?` still marked `rule: ~`, `!` entity has no profile file, `p` pending file exists, and `u` an unmapped `NOT NULL` column has no default. Strict mode fails on any issue, including removed fields. With strict mode off, issue fields are exported in clear and the report is printed as a warning.

Use the scan command to create a profile, review schema changes, check in CI, or merge pending changes:

```bash
bin/console vagabit:subset:anonymization:scan public_customers --profile=gdpr --target=dir --write
bin/console vagabit:subset:anonymization:scan public_customers --check --format=json
bin/console vagabit:subset:anonymization:scan public_customers --check --format=github
bin/console vagabit:subset:anonymization:scan public_customers --target=dir --merge
```

Without `--write`, the command prints the deterministic YAML it would create. A new profile receives complete entity files with IDs/FKs marked `keep` and other fields set to `rule: ~`. For an existing profile, newly scoped entities receive complete files; changes to existing entities become idempotent `*.pending.yaml` files containing only `added`, `removed`, and `changed` entries. Review those differences, replace review markers with a strategy or `keep: true`, then run `--merge`. Pending table changes use `tables.pending.yaml` with the same delta keys grouped by table. Pending files are never loaded as rules. The config target writes `config/packages/subset_anonymization.yaml`; config-target pending files live under `config/subset/pending/<profile>/`, outside Symfony's package configuration directory.

The scope is computed from Doctrine metadata without reading entity rows. It follows the collector's owning-to-one and configured many-to-many edges, explicit `referencing` selections, and reverse-reference autodiscovery depth/exclusions; inherited entity classes and embeddable fields are included. Short-name collisions are placed in namespace subfolders. See [Upgrade to 1.4.0](../UPGRADE.md) for directory-configuration setup notes.

For `--target=config`, pending files are stored under `config/subset/pending/<profile>/`, never in `config/packages`. `--merge --target=config` updates only `config/packages/subset_anonymization.yaml`; it refuses to merge a profile that is not owned by that file. `--target=dir` keeps pending files beside the corresponding entity files.

Custom anonymizers receive the original PHP field value and an `AnonymizationContext` (including the entity, field, identifier, original database value, and configured options) and return the replacement PHP value. The bundle converts that return value with the mapped Doctrine type before writing the dump:

```php
use Vagabit\SubsetBundle\Anonymization\AnonymizationContext;
use Vagabit\SubsetBundle\Anonymization\FieldAnonymizerInterface;

final class NameAnonymizer implements FieldAnonymizerInterface
{
    public function anonymize(mixed $value, AnonymizationContext $context): mixed
    {
        return $context->options['replacement'] ?? '[redacted]';
    }
}
```

Code-based `DumpConfig` instances accept an `anonymization` array or `AnonymizationConfig` value object with the same `secret`, `default_strategy`, and `entities` keys.

## Full database anonymization

Full-database workflows require a named anonymization profile so every mapped field and every configured unmapped column is checked strictly before work starts. A field marked `rule: ~`, a missing profile classification, a changed field type, or a removed profile field aborts the operation. Fully unmapped tables with no table rules remain unchanged and are listed as warnings. To intentionally produce a plain copy, use `anonymization: none` together with `allow_plain: true` (or `--allow-plain`); the plain-data guard still applies.

### Anonymize a full database copy in place

Configure a rootless dump with a reviewed profile. Its entity manager may be your normal/default connection; the command's `--connection` names the separate target connection:

```yaml
vagabit_subset:
    dumps:
        full_development_copy:
            options:
                full: true
            anonymization: gdpr
```

Create the target database first. PostgreSQL and MySQL/MariaDB copy helpers require an empty target database and the matching `pg_dump`/`pg_restore` or `mysqldump`/`mysql` utilities on `PATH`; passwords are passed through `PGPASSWORD` or `MYSQL_PWD`, not command arguments. SQLite copying replaces a file-backed target database. The temporary native dump/copy files are permission-restricted and removed after a successful operation; keep the target and temporary storage protected because the copied source data is not anonymized yet.

```bash
# Copy the default database into an empty PostgreSQL/MySQL target, then anonymize it.
bin/console vagabit:subset:anonymize-database full_development_copy --connection=anon --copy-from=default

# An already-created target must be a copy of the default connection when --copy-from is omitted.
bin/console vagabit:subset:anonymize-database full_development_copy --connection=anon --dry-run
bin/console vagabit:subset:anonymize-database full_development_copy --connection=anon --force --batch-size=2000

# Emit only SQL-translatable rules; the optional path is created with restricted permissions.
bin/console vagabit:subset:anonymize-database full_development_copy --connection=anon --sql-only=var/anonymize.sql
```

The command refuses a target that resolves to the source database, even with `--force`; the source and target must also use the same DBMS platform. Without `--force`, interactive runs ask for confirmation, and non-interactive runs require it. `--dry-run` reports row counts and the SQL/PHP rule split per table without copying or changing data. With `--copy-from`, a dry run validates and reports against the source but does not create the copy.

The in-place pass uses native SQL for conservative `fixed`, `null`, and platform-safe rules, then keyset-paginates PHP-required rules in committed batches. PostgreSQL SQL HMAC requires the `pgcrypto` extension; on MySQL/MariaDB and SQLite HMAC is processed in PHP. `--sql-only` fails with the fields that require PHP; **the generated script embeds the resolved HMAC secret**, so treat it as sensitive and do not commit or share it. The command does not create schema or write the final native dump file; run `pg_dump` or `mysqldump` against the anonymized target when a native artifact is needed.

Review warnings before running: fixed/null replacements on unique-indexed fields can violate constraints, and database triggers or cascades may fire during updates. A failure can leave completed PHP batches or SQL table updates in place; rerun only from a fresh target copy because strategies such as HMAC are not generally idempotent.

### Stream a full SQL or CSV export

The `--full` flag streams every physical table through the anonymizer without collecting a subset graph or creating another database. The selected dump must be rootless and use a strict profile; schema output, entity/table roots, incremental mode, deletion, and summary are incompatible. It exports rows only, not DDL, so the destination must already have a compatible schema.

```yaml
vagabit_subset:
    dumps:
        full_sql_export:
            options:
                full: true
                header: rich
            anonymization: gdpr
            format: sql
```

```bash
bin/console vagabit:subset:dump full_sql_export
bin/console vagabit:subset:dump full_sql_export --full --format=sql
bin/console vagabit:subset:dump full_sql_export --full --format=csv
```

SQL output can be loaded into a compatible schema with `vagabit:subset:import`; CSV output is one file per table and is not imported by the bundle. Foreign-key checks are disabled in streamed SQL output, as in the import path, so table order does not need dependency-cycle collection. Full exports still validate the complete profile before opening output files and use bounded batches; database ordering is keyset-based when a primary key exists.

## Incremental dumps

Incremental dumps compare the collected graph with a manifest containing a key and fingerprint for each record. The default store writes `<manifest_dir>/<dump>.manifest.json`; `incremental.enabled` defaults to `true`, and `manifest_dir` defaults to `%kernel.project_dir%/var/subset`. A normal full dump continues to export the complete graph and updates its manifest only after a successful, non-dry-run export. Use `--no-manifest-update` to leave the stored state unchanged.

```yaml
vagabit_subset:
    incremental:
        enabled: true
        manifest_dir: '%kernel.project_dir%/var/subset'
    dumps:
        customer_orders:
            incremental:
                default_mode: changes # Optional; when omitted, normal invocation remains a full dump.
            entities:
                - class: App\Entity\PurchaseOrder
                  change_detection: both
                  version_field: updatedAt
```

Select a mode on the command line:

```bash
bin/console vagabit:subset:dump customer_orders --incremental=new
bin/console vagabit:subset:dump customer_orders --incremental=changes
bin/console vagabit:subset:dump customer_orders --incremental=report
bin/console vagabit:subset:dump customer_orders --incremental=changes --no-manifest-update
bin/console vagabit:subset:dump customer_orders --incremental=changes --incremental-reset
```

Bare `--incremental` means `changes`. The modes behave as follows:

- `new` exports only keys not present in the previous manifest. Modified records are reported but not exported, and their previous fingerprint/version remains in the next manifest so they stay visible on later `new` runs.
- `changes` exports new rows as SQL `INSERT`s and modified rows as identifier-based SQL `UPDATE`s. CSV exporters keep inserts in `<table>.csv` and write modified rows to `<table>.updates.csv`.
- `report` exports no delta and never updates the manifest. It still writes `<dump>.changes.json` beside the first output destination and displays the per-entity New / Modified / Unchanged / Gone table. `--dry-run` with an incremental mode also writes the report file but does not write a dump or update the manifest.

Fingerprints are SHA-256 hashes of normalized raw database columns, calculated before anonymization; fingerprinting uses the already-collected rows and adds no SQL queries. The default per-entity strategy is `hash`. Set `change_detection: timestamp` with a mapped `version_field` to classify a record as modified when that value differs; `both` requires the version to advance and the row hash to differ. `version_field` is a Doctrine mapped field name. Join-table and unmapped rows use hash detection.

Every collected record is classified as new, modified, unchanged, or gone. Gone records are included in the report and removed from the next manifest, but no DELETE statements are generated. Collection still traverses the full subset before planning the delta, so new children reachable only through unchanged parents are discovered. Dependencies on unchanged rows are omitted from the delta and produce a warning; the target is expected to already contain those rows. This workflow is intended for subset-to-replica imports where identifiers remain compatible.

The manifest stores a hash of the dump's entities, filters, options, and effective anonymization configuration. A mismatch warns that gone-record results may be misleading; `--incremental-reset` ignores the previous manifest and treats all current records as new. Manifest JSON includes a format version, rejects corrupt or unknown versions, and is written by temporary-file-plus-rename. To use another backend, implement `ManifestStoreInterface::load()` and `ManifestStoreInterface::save()` and replace the `Vagabit\SubsetBundle\Incremental\ManifestStoreInterface` service alias with your implementation.

## Code-based dumps

Create a service implementing `DumpProviderInterface`, return `DumpConfig` instances from `getDumps()`, and tag/autoconfigure the service. When using the bundle's service configuration, implementations are tagged automatically.

```php
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\DumpProviderInterface;
use Vagabit\SubsetBundle\Config\TableSelection;

final class FixtureDumps implements DumpProviderInterface
{
    public function getDumps(): iterable
    {
        yield new DumpConfig(
            name: 'recent-orders',
            entityManager: 'default',
            entities: [new EntitySelection(\App\Entity\PurchaseOrder::class, where: ['status' => 'paid'], limit: 100)],
            tables: [
                new TableSelection('doctrine_migration_versions'),
                TableSelection::fromConfig(['table' => 'legacy_order_flags', 'linked' => true]),
            ],
            options: new DumpOptions(includeUnmappedTables: true, unmappedTablesExclude: ['messenger_messages']),
            outputDirectory: dirname(__DIR__).'/var/subsets',
        );
    }
}
```

Code-based `DumpConfig` values accept `DumpOptions` or an options array. Global YAML output settings are available to YAML-defined dumps; a code-defined dump should supply its own `outputDirectory` or `outputFile` unless the bundle's global output directory is otherwise supplied through service configuration.

## Export formats

The default format is `sql`. Set `format` globally or on an individual dump to select one or several registered formats; a per-dump value overrides the global value. The built-in formats are `sql` and `csv`. The command-line `--format` option overrides both for that invocation and may be repeated or given a comma-separated list:

```yaml
vagabit_subset:
    format: [sql, csv]
    csv_null_value: '' # CSV representation of a database NULL; defaults to an empty field.
    dumps:
        reports:
            format: csv
            entities:
                - App\Entity\PurchaseOrder
```

```bash
bin/console vagabit:subset:dump reports --format=csv
bin/console vagabit:subset:dump reports --format=sql,csv
bin/console vagabit:subset:dump reports --format=sql --format=csv
```

SQL writes `<output-dir>/<dump>.sql` and supports optional schema output. CSV writes a directory `<output-dir>/<dump>/` containing one `<table>.csv` per table represented in the graph, including join tables and tables used by joined inheritance. Each file has a header row containing the union of that table's columns and records in dependency order. Table names are sanitized for file names, with numeric suffixes added if sanitized names collide. A configured `output_file` is used as the exact destination path when one format is selected; it cannot be used when multiple formats are selected. With multiple formats, each exporter resolves its own path beneath the configured output directory. The graph is collected once and shared across all selected exporters; `DumpResult::outputs` maps each format to its output path, while `file` and `format` continue to identify the first output.

CSV fields follow RFC 4180 quoting. Booleans are written as `1` / `0`, and binary strings and stream values are hexadecimal. `csv_null_value` controls the text written for SQL `NULL` (default `''`); CSV has no distinct standard representation for NULL and an empty string, so select a sentinel such as `NULL` if that distinction matters. Existing files in a CSV output directory that are not part of a later export are not deleted. CSV schema output is unsupported, and the bundle importer supports SQL only.

### Implementing a custom exporter

Implement `Vagabit\SubsetBundle\Exporter\DumpExporterInterface` and register the implementation as a Symfony service. Bundle service autoconfiguration tags implementations automatically; manual service registration can use the `Vagabit\SubsetBundle\Exporter\DumpExporterInterface` tag. The `getFormat()` value is the format name used by configuration and `--format`; it must be unique among registered exporters. `getOutputPath($directory, $dumpName)` determines the default destination under an output directory. Implement `validate(ExportContext $context)` for checks that must pass before any selected exporter writes; the dumper validates all exporters before collecting the graph.

`DumpExporterInterface` emphasizes that the graph has already been collected and the implementation is responsible for serializing it. Other reasonable names include `SubsetExporterInterface` or `DumpFormatInterface`.

The export method receives the collected `DumpGraph` and an `ExportContext` with the `DumpConfig`, ORM `EntityManagerInterface`, resolved output path, schema mode (`none`, `full`, or `involved`), and database metadata. `DumpGraph::orderedRecords()` provides dependency order; use `DumpGraph::records()` for the original row values when deferred cycle updates are relevant, since ordered records can contain temporary NULL values for SQL cycle breaking. Resource-backed column values are materialized as strings when added to the graph, so all exporters see the same value. Formats other than SQL should reject unsupported schema modes, and the built-in importer will not import them.

For common data formats, extend one of the base classes instead of implementing the full graph traversal:

- `AbstractTableDumpExporter` groups rows by table and supplies a `TableInfo` with the ordered column union, binary-column information, and row count. Override `begin`, `beginTable`, `writeRow`, `endTable`, and `end` as needed. This is the model used by the built-in CSV exporter.
- `AbstractRowDumpExporter` calls `writeRow(Record $record, array $values)` for each record in dependency order. Values are complete by default; override `deferCycleColumns()` to receive the temporary NULL values used for cycle breaking and implement `writeDeferredUpdate()` to serialize the deferred values after all rows.

#### Interface method reference

`DumpExporterInterface` has four required methods:

- `getFormat(): string` — Return a stable, non-empty format name, preferably lowercase. This name is the key used in dump configuration, `--format`, and `DumpResult::outputs`; it must be unique among registered exporters.
- `getOutputPath(string $directory, string $dumpName): string` — Return the complete default file or directory path for the format. This method should only calculate the path and perform no filesystem I/O. A configured `output_file` takes precedence for a single-format dump; multi-format dumps use each exporter's resolved path.
- `validate(ExportContext $context): void` — Check whether the dump options, schema mode, and destination are supported. The dumper calls this for every selected exporter before collecting the graph or writing any output. Throw an exception to reject the request; do not create directories or files. The abstract bases also invoke their final validation method at export start, so validation overrides must be repeatable and side-effect free.
- `export(DumpGraph $graph, ExportContext $context): void` — Serialize the already-collected graph to `context->outputPath`; do not collect entities again. Release opened resources when writing fails. Exporters run in selected-format order, and a failure does not roll back outputs already written by earlier exporters.

`ExportContext` is immutable for one export. Its `dump` and `entityManager` identify the configured source, `outputPath` is the resolved destination for this format, `schemaMode` is `none`, `full`, or `involved`, and `metadata` contains available dump/database values. `DumpGraph::orderedRecords()` provides dependency order and can contain temporary nulls for cycle-breaking columns; `records()` contains the original values and `deferredUpdates()` provides values needed for a later update.

#### Table-by-table base class

The final `validate()` checks that schema output is disabled, then calls the optional `validateDestination(ExportContext $context): void` hook. The final `export()` treats `outputPath` as a directory, creates it, and drives the following hooks in order:

- `begin(ExportContext $context): void` — Optional; called once before table grouping and writing. Initialize output-level state or resources here. If it succeeds, `end()` is guaranteed in a `finally` block.
- `beginTable(TableInfo $table, ExportContext $context): void` — Optional; called before writing each table's rows. Open a table-specific destination or emit its header. If it succeeds, `endTable()` is guaranteed in a `finally` block.
- `writeRow(array $row, Record $record, TableInfo $table): void` — Required; serialize one original record. `$row` has every key in `$table->columns`, in first-seen order, with `null` for columns absent from this record. It contains original values, not the temporary cycle-breaking values from `orderedRecords()`.
- `endTable(TableInfo $table): void` — Optional; called after a table's rows, including when row writing throws. Release table-level resources. It is not called if `beginTable()` itself throws.
- `end(ExportContext $context): void` — Optional; called after table processing, including when a table or row fails, as long as `begin()` completed successfully. Flush and release export-level resources.

`TableInfo` provides the logical `name`, the ordered union of `columns`, the `binaryColumns` marked by any record, and `recordCount`. Its `isBinary(string $column): bool` helper checks the binary-column list. The base also provides `ensureDirectory(string $directory, string $errorMessage): void`, `openFile(string $file, string $errorMessage)`, and `closeFile($handle): void`; `openFile()` creates/truncates a locked writable stream, which must be released with `closeFile()`.

#### Row-by-row base class

The final `validate()` checks that schema output is disabled, then calls the optional `validateDestination(ExportContext $context): void` hook. The final `export()` treats `outputPath` as a file, creates its parent directory, and drives these hooks:

- `begin(ExportContext $context): void` — Optional; called once before the first row. Initialize or open output resources. If it succeeds, `end()` is guaranteed in a `finally` block.
- `writeRow(Record $record, array $values): void` — Required; serialize one record in dependency order. By default, `$values` contains the original complete values.
- `deferCycleColumns(): bool` — Optional; defaults to `false`. Return `true` only if the format can write cycle-breaking columns later; row values may then contain temporary nulls for those columns.
- `writeDeferredUpdate(DeferredUpdate $update): void` — Optional unless `deferCycleColumns()` returns `true`. Called after every row for each deferred update; the update contains the original record and the original column values to restore. The base implementation throws `LogicException`, so opting in requires an override.
- `end(ExportContext $context): void` — Optional; called after rows and deferred updates, even if they fail, as long as `begin()` completed successfully. Flush and release resources.

This base provides `ensureDirectory(string $directory, string $errorMessage): void` for creating a directory and its parents. Neither base calls its cleanup hook if the corresponding `begin()` hook throws; make each begin hook clean up any partially acquired resources before throwing.

For example, a simple newline-delimited JSON exporter can use the row-by-row base class:

```php
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Exporter\AbstractRowDumpExporter;
use Vagabit\SubsetBundle\Exporter\ExportContext;

final class NdjsonDumpExporter extends AbstractRowDumpExporter
{
    /** @var resource|null */
    private $handle = null;

    public function getFormat(): string
    {
        return 'ndjson';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dumpName.'.ndjson';
    }

    protected function begin(ExportContext $context): void
    {
        $this->handle = fopen($context->outputPath, 'wb');
        if ($this->handle === false) {
            throw new \RuntimeException(sprintf('Unable to write NDJSON dump to "%s".', $context->outputPath));
        }
    }

    protected function writeRow(Record $record, array $values): void
    {
        $line = json_encode(['table' => $record->table, 'values' => $values], JSON_THROW_ON_ERROR);
        if (fwrite($this->handle, $line."\n") === false) {
            throw new \RuntimeException('Unable to write an NDJSON row.');
        }
    }

    protected function end(ExportContext $context): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
```

The graph is shared, but output writes happen in selected-format order. If an exporter fails while writing, files already written by earlier exporters are left in place; use temporary paths and a publish/rename strategy in a custom exporter if atomic publication is required.

## Commands

Run all configured dumps:

```bash
bin/console vagabit:subset:dump
```

Run only selected dumps or override the configured output directory for this invocation:

```bash
bin/console vagabit:subset:dump orders reference_data
bin/console vagabit:subset:dump orders --output-dir=/tmp/order-dump
bin/console vagabit:subset:dump orders --schema
bin/console vagabit:subset:dump orders --involved-schema
bin/console vagabit:subset:dump orders --format=csv
bin/console vagabit:subset:dump orders --format=sql,csv
bin/console vagabit:subset:dump orders --header=rich
bin/console vagabit:subset:dump orders --no-deterministic
bin/console vagabit:subset:dump --list
bin/console vagabit:subset:dump orders --quiet
bin/console vagabit:subset:dump orders --dry-run
bin/console vagabit:subset:dump orders --incremental=changes
bin/console vagabit:subset:dump orders --incremental=report
bin/console vagabit:subset:dump orders --delete
bin/console vagabit:subset:dump orders --delete --force
bin/console vagabit:subset:dump orders --delete --disable-foreign-keys
bin/console vagabit:subset:dump orders --delete --dry-run
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42 --autodiscovery
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42,43,44 --autodiscovery-depth=2
bin/console vagabit:subset:dump orders --autodiscovery --autodiscovery-depth=3 --autodiscovery-exclude='App\Entity\AuditLog'
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42 --autodiscovery --summary
bin/console vagabit:subset:dump orders --summary
bin/console vagabit:subset:dump orders --profile
bin/console vagabit:subset:dump local_fixture --allow-plain
bin/console vagabit:subset:anonymization:scan orders --profile=gdpr --write
bin/console vagabit:subset:anonymization:scan orders --check --format=github
bin/console vagabit:subset:anonymization:scan orders --check --format=yaml
bin/console vagabit:subset:anonymization:scan orders --merge
```

The output-directory override writes a format-specific destination for each selected dump (`<dump>.sql` for SQL and a `<dump>/` directory for CSV). The command displays every output path and a seed-entity progress bar; `-q` / `--quiet` suppresses all command output. An unknown dump or format is an error and returns a non-zero command status.

`vagabit:subset:anonymization:scan [dump ...]` supports `--profile`, `--target=config|dir`, `--write`, `--check`, `--merge`, and `--format=text|json|github|yaml`. Without `--write`, it prints the deterministic files it would generate. `--check` validates only and exits non-zero when any issue exists; use `--format=json` or `--format=github` for CI. `--merge` applies reviewed pending deltas and leaves files containing `rule: ~` in place.

`--profile` prints elapsed time, SQL query counts, row counts, and memory deltas for seed selection, graph traversal batches, ordering, incremental planning, manifest saves, and each exporter. It also reports total queries and peak memory. Nested phase values are inclusive and overlap; query counting is enabled only while the profile option is active. For representative results, use `--env=prod --no-debug` to avoid Doctrine's debug profiler retaining every query.

`--incremental[=new|changes|report]` selects an incremental mode; without a value it means `changes`. A dump may configure `incremental.default_mode` to use a mode on ordinary invocations. Incremental mode cannot be combined with `--delete`, `--summary`, `--check-cycles`, or `--list`. Use `--no-manifest-update` to inspect or export without advancing the stored state, and `--incremental-reset` to ignore the old manifest for the selected run. The latter requires `--incremental`.

`--header=none|simple|rich` overrides the SQL comment header mode for the selected export. It cannot be combined with `--delete`, `--summary`, `--list`, or `--check-cycles`.

`--dry-run` collects the configured graph but writes no export files. With `--delete`, it reports the number of matching rows without changing the database; no confirmation is needed for this read-only preview. `--delete` removes the selected records and their collected dependencies in a transaction, asking for confirmation before each dump. Use `--force` to skip confirmation; non-interactive deletion without `--force` is refused. `--disable-foreign-keys` is available only with `--delete` and asks the active platform to disable and restore its foreign-key checks. Delete mode cannot be combined with export-only options such as `--output-dir`, `--format`, `--schema`, or `--involved-schema`.

`--entity` and `--ids` select one seed entity class and one or more of its identifiers for a single command. IDs are comma-separated, for example `--ids=42` or `--ids=42,43,44`. Without a dump name this builds an ad-hoc `adhoc` dump using the global output directory, format, options, and anonymization. With one dump name it replaces only that dump's entity selections, preserving its options, anonymization, manager, and output settings. `--ids` requires `--entity`, and `--entity` cannot be combined with multiple dump names.

If the seed entity has a multi-column (composite) primary key, write each ID as `field=value` pairs separated by semicolons; commas still separate records. For an `OrderLine` identified by `order` and `line`:

```bash
bin/console vagabit:subset:dump --entity='App\Entity\OrderLine' --ids='order=1;line=2,order=1;line=3'
```

This selects two order lines, `(order 1, line 2)` and `(order 1, line 3)`, and matches the composite ID maps accepted by YAML `ids` and `ids_file`. Empty IDs and malformed pairs are rejected.

`--autodiscovery` and `--no-autodiscovery` temporarily enable or disable discovery. `--autodiscovery-depth` accepts a positive integer or `null`/`unlimited`; `--autodiscovery-exclude` accepts repeated class names or comma-separated names and replaces the configured exclusion list for that run. These overrides apply to every selected dump. For deletion, cut-off non-nullable references make the operation fail before rows are removed; nullable cut-offs are reported as warnings.

`--summary` collects the selected graph without anonymizing it or writing files. It reports counts per entity and `table <name>`, reverse depths, discovered referencing associations, rows cut off by a finite depth limit, total records, maximum reverse depth, and BFS levels. It can be used with configured or ad-hoc selection, but not with `--delete`, `--dry-run`, `--format`, `--output-dir`, `--schema`, `--involved-schema`, or `--check-cycles`.

Deletion is also available as the autowired `Vagabit\SubsetBundle\Dumper\SubsetDeleter` service. Its `delete(DumpConfig $dump, bool $dryRun = false, ?DumpProgressListenerInterface $progress = null, bool $disableForeignKeys = false): DeleteResult` method exposes the same preview and foreign-key behavior without a command; confirmation is a CLI concern. Deletion collects original database values without applying anonymization, so configured anonymization does not affect its predicates or source rows. `DeleteResult` provides the graph's `recordCount`, `entityCounts` and `warnings`, plus `deletedRows` (the actual affected rows, or the matching-row count for a dry run) and `dryRun`. Inject `SubsetDumper` and pass `dryRun: true` to its `dump()` method to preview an export without invoking exporters or writing files.

When foreign keys remain enabled, deletion follows reverse dependency order and nulls nullable cycle-breaking references before deleting. If a row outside the collected subset references a row being deleted, the database rejects the delete and the transaction is rolled back. Disabling constraints may leave such outside rows orphaned; use it only when that is acceptable and the database user has the required privileges.

Import a configured dump by name with `vagabit:subset:import`. By default the command disables foreign-key checks for the duration of the import and restores them afterward; pass `--no-disable-foreign-keys` to keep checks enabled. The command asks for confirmation interactively; use `--force` to skip it, and `--input-dir` to load `<dump>.sql` from another directory. The file is read and executed in chunks. Unless the dump contains its own transaction statements (`transaction: true`), consecutive data statements are wrapped in a single transaction, and that transaction is rolled back if one of its statements fails.

```bash
bin/console vagabit:subset:import orders
bin/console vagabit:subset:import orders --input-dir=/tmp/order-dump --force
bin/console vagabit:subset:import orders --no-disable-foreign-keys
```

`--schema` adds DDL for every mapped table and sequence, plus live introspected DDL for unmapped tables with records in the dump, to the beginning of each SQL dump file. `--involved-schema` instead adds DDL only for tables that contain dumped records, removing foreign keys to excluded tables. The schema is emitted before transaction and foreign-key setup statements; the two options cannot be used together.

## Checking for dependency cycles

Run `bin/console vagabit:subset:dump --check-cycles [dump ...]` to collect the selected dumps without writing any SQL file and report dependency cycles between records. Each cycle is printed as a chain of record keys (`A -> B -> A`) followed by one line per dependency. The command exits with a failure status when a cycle is found.

## Behavior and limitations

- Owning to-one associations are followed recursively with an iterative queue, so long chains do not consume PHP call-stack depth. Inverse many-to-many traversal is configurable through `follow_many_to_many`; owning many-to-many associations include matching join-table rows unless the mode is `none`.
- Single-table and joined inheritance rows are included. Composite identifiers are used for matching records. Column matching is case-insensitive to accommodate platforms that normalize column names.
- Database values are read through DBAL and literals/identifiers are rendered for the active Doctrine platform. Binary and blob fields are emitted as platform-specific binary literals.
- Cycles are reported as SQL comments in the dump and as command warnings. The graph still emits each record once; use `disable_foreign_keys` where the platform/user allows it. Cyclic foreign keys cannot be topologically ordered, and turning off constraints may require elevated privileges or platform-specific permissions (notably PostgreSQL's replication role); Oracle requires the involved constraints to be declared deferrable.
- SQL Server identity columns are bracketed with `IDENTITY_INSERT`. PostgreSQL and SQLite sequence reset statements are emitted only when `reset_sequences` is enabled. Other engines generally advance generated identity values when explicit IDs are imported, but sequence behavior can depend on the platform and schema.
- Schema export is optional. It includes ORM-mapped tables and sequences and the live DDL for unmapped tables represented in the collected graph; triggers, stored procedures, and database-side generated values are not exported. Raw unmapped-table `where` predicates are trusted configuration, not user filters.
- Unmapped tables are selected explicitly or with `include_unmapped_tables`; they are not recursively discovered from foreign keys. A linked row can depend on records already in the graph, but its other foreign-key targets are not added automatically. Large whole-table or automatic selections use memory like the rest of the graph; use `max_records` and `unmapped_tables_exclude` to control size.
- Profiles validate mapped entities and, when `dump_unmapped_columns: true`, unmapped columns on mapped entity tables. Rows in fully unmapped tables selected through `tables:` or `include_unmapped_tables` are not anonymized or profile-validated.
- Built-in strategies do not include Faker/format-preserving generation, JSON-path anonymization, or date shifting. Use a custom `FieldAnonymizerInterface` for application-specific mapped-field transformations; custom anonymizers are not available for unmapped table columns.
- Rows, lazy proxies, lazy many-to-many collections and join-table rows are loaded in batches (one query per table, class or association and per batch of 500), so the number of queries depends on the depth of the graph, not on the number of records. The SQL file is streamed to disk while it is written.
- Large selections are held in memory while the dependency graph is built. Keep seed sets appropriately scoped.
- The bundle emits PSR-3 debug messages through the configured logger while collecting and writing dumps.