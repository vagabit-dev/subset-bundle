# Vagabit Subset Bundle

Database subsetting is the process of extracting a smaller, representative slice of data from a large production database into a non-production environment. 

Vagabit Subset Bundle exports selected Doctrine ORM records, recursively including the entities referenced by owning foreign-key associations. The records are emitted as SQL `INSERT` statements with referenced rows before dependent rows. Owning many-to-many relations also include their join-table rows.

The SQL is intended for fixture creation, focused database analysis or customer data export. By default it contains database records only; the command can optionally include the full mapped schema or just the schema for tables involved in the dump. Import it using the same database platform and an account with the required permissions.

Example use cases:

 * Extract and anonymize a subset of entities (and related entities) to create meaningful fixtures for tests (automated, UAT etc.)
 * GDPR, CCPA, and HIPAA Compliance: Minimizing the footprint of Personally Identifiable Information (PII) or Protected Health Information (PHI) across non-production environments to shrink the compliance scope.
 * Safe Third-Party & Offshore Access: Providing external contractors, vendors, or support partners with realistic—but stripped-down and anonymized—datasets to troubleshoot issues without exposing the full customer base.
 * Tenant Offboarding & Data Portability: Extracting all relational records belonging to a single enterprise customer when they leave a SaaS platform and request a portable export of their data.
 * Selective Data Archiving: Moving historical records (such as closed accounts or transactions older than seven years) out of the primary transactional database into cold storage while preserving complete relational history.

## Requirements

- PHP 8.1 or later
- Symfony 6.4, 7, or 8
- Doctrine ORM 2.15 or 3.x and DBAL 3.6 or 4.x
- DoctrineBundle 2.10 or later

## Installation

```bash
composer require vagabit/subset-bundle
```

When Symfony Flex can find this bundle's recipe on a configured recipe endpoint, it registers `Vagabit\SubsetBundle\VagabitSubsetBundle` and creates `config/packages/subset.yaml` with a commented configuration example. The recipe is included in this repository at `recipe/vagabit/subset-bundle/1.0`; it can be published to Symfony's recipes-contrib repository or served from a private Flex recipe endpoint.

For a private endpoint, add its index URL to the application's `extra.symfony.endpoint` list in `composer.json` (keeping the standard Symfony endpoint as well), and enable contrib recipes if appropriate:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://recipes.example.com/index.json",
                "https://api.github.com/repos/symfony/recipes/contents/index.json?ref=main"
            ],
            "allow-contrib": true
        }
    }
}
```

After the recipe is available from the configured endpoint, run `composer require vagabit/subset-bundle`. If Flex recipes are not used, register the bundle manually and copy the example from `recipe/vagabit/subset-bundle/1.0/config/packages/subset.yaml` to `config/packages/subset.yaml`.

## YAML configuration

The root configuration key is `vagabit_subset`. Configure a global output directory, then add named dumps. Each entity can be expressed as a class name or as a selection with inline `ids`, an `ids_file`, a custom `selector`, Doctrine repository `where` criteria, and an optional `limit`.

```yaml
# config/packages/subset.yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    options:
        disable_foreign_keys: true
        follow_many_to_many: owning
        max_records: 50000
        reset_sequences: false
        transaction: false
        dump_unmapped_columns: true
        insert_batch_size: 1
    dumps:
        orders:
            entity_manager: default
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
        reference_data:
            output_file: '%kernel.project_dir%/var/subsets/reference.sql'
            entities:
                - App\Entity\Country
```

`output_dir` may be configured globally or per dump. A dump can instead set `output_file`; it cannot set both `output_dir` and `output_file`. If a global directory and per-dump directory are both set, the dump directory wins. If no output destination is configured, dumping that dump fails with a clear error.

`ids` is a list of scalar identifiers for single-column IDs, or a list of associative ID maps for composite identifiers:

```yaml
entities:
    - class: App\Entity\LocalizedMessage
      ids:
          - { locale: en, messageKey: welcome }
```

`where` uses Doctrine repository criteria (entity field names, not SQL fragments). Selection filters (`where` and `limit`) apply only to seed entities; `referencing` entities are found by their owning to-one or many-to-many associations to those seeds and are included regardless of seed filters. Their dependencies are recursively included as usual. Each `referencing` entry has a `class` and may have a `referenced` dot-separated association path from the seed entity. When omitted, the referencing entity must point to the seed; when specified, it must point to the entity reached through that path. The optional `property` restricts the match to a path of associations on the referencing class: intermediate segments are joined, and the final segment must be an owning to-one or many-to-many association. Both `referenced` and `property` accept dot-separated mapped association paths. Class-name strings remain supported as shorthand for `{class: ...}`. Set `follow_association: true` on a referencing entry to include all of each matched entity's associations, including inverse and to-many associations; it defaults to `false`. Many-to-many links discovered this way are followed regardless of `follow_many_to_many`. The associated entities then receive normal dependency expansion, so this option can expand the dump significantly.

`follow_many_to_many` accepts `both`, `owning`, or `none`; the legacy booleans `true` and `false` remain supported as aliases for `both` and `none`. The default remains `both` for compatibility. `both` follows owning and inverse many-to-many collections and can expand the dump widely. `owning` follows many-to-many associations only from their owning side, retaining join rows for reachable owners while avoiding expansion from inverse-side seeds; it is the recommended setting when controlling dump growth. `none` omits many-to-many targets and join rows entirely. The setting can be provided globally or overridden per dump.

`max_records` is an optional positive integer that caps the number of exported table records, including join-table rows and rows from inherited entities. It can be set globally or per dump; `null` (the default) means unlimited. If the limit is exceeded, collection aborts with the current record count and counts by table instead of silently truncating the graph.

`dump_unmapped_columns` defaults to `true` and may be configured globally or per dump. When enabled, columns present in the database table but not mapped by Doctrine are included in row inserts and generated schema statements. Set it to `false` to omit those columns from both, which is useful when the dump should contain only fields represented by the entity mapping.

`insert_batch_size` defaults to `1`, which writes one `INSERT` statement per row. Set it to a larger value (for example `500`), globally or per dump, to group consecutive rows of the same table and columns into multi-row `INSERT ... VALUES (...), (...)` statements. The dump gets smaller and imports much faster. Oracle always gets one row per statement, and SQL Server batches are capped at 1000 rows.

`ids_file` accepts a plain-text file (one ID per line), a JSON top-level array, or a CSV file with a header row. One-column CSV files yield scalar IDs; multi-column CSV files and JSON objects support composite IDs. Inline IDs, file IDs, and selector IDs are combined.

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

## Code-based dumps

Create a service implementing `DumpProviderInterface`, return `DumpConfig` instances from `getDumps()`, and tag/autoconfigure the service. When using the bundle's service configuration, implementations are tagged automatically.

```php
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpProviderInterface;

final class FixtureDumps implements DumpProviderInterface
{
    public function getDumps(): iterable
    {
        yield new DumpConfig(
            name: 'recent-orders',
            entityManager: 'default',
            entities: [new EntitySelection(\App\Entity\PurchaseOrder::class, where: ['status' => 'paid'], limit: 100)],
            outputDirectory: dirname(__DIR__).'/var/subsets',
        );
    }
}
```

Code-based `DumpConfig` values accept `DumpOptions` or an options array. Global YAML output settings are available to YAML-defined dumps; a code-defined dump should supply its own `outputDirectory` or `outputFile` unless the bundle's global output directory is otherwise supplied through service configuration.

## Command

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
bin/console vagabit:subset:dump --list
bin/console vagabit:subset:dump orders --quiet
```

The override writes one `<dump>.sql` file per selected dump. The command displays status messages and a seed-entity progress bar; `-q` / `--quiet` suppresses all command output. An unknown dump is an error and returns a non-zero command status.

Import a configured dump by name with `vagabit:subset:import`. By default the command disables foreign-key checks for the duration of the import and restores them afterward; pass `--no-disable-foreign-keys` to keep checks enabled. The command asks for confirmation interactively; use `--force` to skip it, and `--input-dir` to load `<dump>.sql` from another directory. The file is read and executed in chunks. Unless the dump contains its own transaction statements (`transaction: true`), consecutive data statements are wrapped in a single transaction, and that transaction is rolled back if one of its statements fails.

```bash
bin/console vagabit:subset:import orders
bin/console vagabit:subset:import orders --input-dir=/tmp/order-dump --force
bin/console vagabit:subset:import orders --no-disable-foreign-keys
```

`--schema` adds DDL for every mapped table and sequence to the beginning of each dump file. `--involved-schema` instead adds DDL only for tables that contain dumped records, removing foreign keys to excluded tables. The schema is emitted before transaction and foreign-key setup statements; the two options cannot be used together.

## Behavior and limitations

- Owning to-one associations are followed recursively with an iterative queue, so long chains do not consume PHP call-stack depth. Inverse many-to-many traversal is configurable through `follow_many_to_many`; owning many-to-many associations include matching join-table rows unless the mode is `none`.
- Single-table and joined inheritance rows are included. Composite identifiers are used for matching records. Column matching is case-insensitive to accommodate platforms that normalize column names.
- Database values are read through DBAL and literals/identifiers are rendered for the active Doctrine platform. Binary and blob fields are emitted as platform-specific binary literals.
- Cycles are reported as SQL comments in the dump and as command warnings. The graph still emits each record once; use `disable_foreign_keys` where the platform/user allows it. Cyclic foreign keys cannot be topologically ordered, and turning off constraints may require elevated privileges or platform-specific permissions (notably PostgreSQL's replication role); Oracle requires the involved constraints to be declared deferrable.
- SQL Server identity columns are bracketed with `IDENTITY_INSERT`. PostgreSQL and SQLite sequence reset statements are emitted only when `reset_sequences` is enabled. Other engines generally advance generated identity values when explicit IDs are imported, but sequence behavior can depend on the platform and schema.
- Schema export is optional and limited to ORM-mapped tables and sequences; triggers, stored procedures, database-side generated values, and records reachable only through non-ORM foreign keys are not exported. Filters are for seed selection, not arbitrary SQL predicates.
- Rows, lazy proxies, lazy many-to-many collections and join-table rows are loaded in batches (one query per table, class or association and per batch of 500), so the number of queries depends on the depth of the graph, not on the number of records. The SQL file is streamed to disk while it is written.
- Large selections are held in memory while the dependency graph is built. Keep seed sets appropriately scoped.
- The bundle emits PSR-3 debug messages through the configured logger while collecting and writing dumps.

## Development

```bash
composer install
composer test
```

The test suite includes graph ordering/cycle cases, configuration/extension behavior, command behavior, and SQL dialect/literal checks. SQLite integration tests use an in-memory database and require the `pdo_sqlite` extension. Use `composer test:strict` to fail when any test is skipped.

Docker is available for running tests with a pinned PHP version without installing PHP locally. Use `make` for short commands; the default PHP version is 8.3:

```bash
make test
make test PHP=8.2
make test-lowest
make test-highest
make test-all
```

`make test-lowest` uses PHP 8.1 with the lowest supported dependencies, while `make test-highest` uses PHP 8.4 with the newest dependencies. `make test-all` runs both ends of the matrix plus the default PHP version. Each PHP version has its own Docker image and `vendor/` volume, so changing versions does not overwrite the host's dependencies. Composer's lock file is still generated in the project directory and ignored by Git.

```bash
make shell
make help
make clean
```

Use `make clean` to remove the named dependency volumes for PHP 8.1–8.4.

## License

MIT. See [LICENSE](LICENSE).
## Checking for dependency cycles

Run `bin/console vagabit:subset:dump --check-cycles [dump ...]` to collect the selected dumps without writing any SQL file and report dependency cycles between records. Each cycle is printed as a chain of record keys (`A -> B -> A`) followed by one line per dependency. The command exits with a failure status when a cycle is found.
