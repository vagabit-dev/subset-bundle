# Anonymize selected fields

An export can carry personal information into a less protected environment. Anonymization rules change selected values in the export while leaving the source database unchanged. Start with only the fields that need protection, then use a reviewed profile when you need a repeatable review of every field.

![Configured personal fields are transformed in the exported record](images/anonymization.svg)

## Anonymization and pseudonymization

**Anonymization** aims to prevent a person from being identified from the exported data. **Pseudonymization** replaces identifying values with other values, often consistently, but another source or key may still link them back to a person. Pseudonymized data may still be personal data. A replacement rule alone cannot guarantee that records are anonymous: combinations of fields can still identify someone.

## Add rules to a dump

Rules are keyed by Doctrine entity class and mapped field name. A field without a rule is copied unchanged. A dump-level rule can be added as follows:

```yaml
dumps:
    public_customers:
        entities:
            - App\Entity\Customer
        anonymization:
            entities:
                App\Entity\Customer:
                    email:
                        strategy: fixed
                        value: '[redacted]'
                    phone: null
```

`fixed` writes the same replacement for every selected row. A field rule set to `null` writes the database `NULL` value. The bundle applies transformations only to the exported values; it does not update records in the source database. Identifier fields cannot be changed by entity anonymization rules.

## Built-in strategies

- `fixed`: write the configured `value`.
- `null`: write a database `NULL` value.
- `field`: copy a scalar value from another mapped field, optionally through a dotted path of to-one relationships.
- `template`: build a value from fixed text and mapped values, such as `user-{key}-{email}`.
- `hmac`: create a stable keyed hash of the original value. Set a secret and optionally an algorithm and output `length`. Protect the secret: anyone who has it can create matching hashes, and matching values may be linkable across records or exports.
- `custom`: call a registered service or class implementing `FieldAnonymizerInterface`.

Set `default_strategy` to apply a strategy to listed fields that have no specific strategy. For example, `email: {}` uses the default. Fields not listed are not changed. Global rules can be overridden for a named dump.

## Write an application-specific rule

A custom anonymizer receives the original PHP value and an `AnonymizationContext` with information about the entity, field, record identifier, database value, and configured options. It returns the replacement value:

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

Register it as a Symfony service or use a no-argument class. Custom anonymizers apply to mapped entity fields, not columns in fully unmapped tables.

## Review fields with an anonymization profile

### Why profiles exist

The rules in [Add rules to a dump](#add-rules-to-a-dump) are a list of fields to change. Fields that are not listed are copied unchanged. This is simple, but it is risky over time: when someone adds a `birthDate` column to `Customer`, nothing tells you that the new column now leaves the database as is. Nobody decided to share it; nobody remembered to protect it.

An **anonymization profile** closes this gap. It is a named list of **every** field of the entities it covers, and it records a decision for each of them, including the fields that are deliberately left unchanged. Because the profile is complete, the bundle can compare it with the current Doctrine mapping and detect any field that has no decision yet.

**Reviewing a field** means that someone, a developer or the person responsible for data protection, has looked at it and decided what happens to it in the export: replace it with a strategy, or keep it unchanged. The profile stores that decision in the configuration, so it is versioned and reviewed with the code. A field is "not reviewed" when it is missing from the profile, is marked `rule: ~`, or its Doctrine type changed since the decision was made.

![Profile review identifies fields that changed and need a decision](images/profile-review.svg)

In short:

| | Dump rules only | Anonymization profile |
| --- | --- | --- |
| Fields listed | Only those to change | Every field |
| Field without a rule | Copied unchanged, silently | Reported as "needs review" |
| New column in an entity | Copied unchanged, silently | Reported as "needs review" |
| Good for | Quick, local exports | Exports that are shared or repeated |

### Choose how review issues are handled: `strict: false` or `strict: true`

A profile can be used in two ways. The `strict` option chooses between them. It defaults to `false` and can be set for all dumps under `vagabit_subset.options` or for a single dump under `dumps.<name>.options`.

- **`strict: false` (default): warn.** The dump runs even when some fields are not reviewed. Each issue is reported as a warning, and the affected values **may be exported unchanged**. Use this while you build a profile, or for exports that never leave your machine. Read the warnings before sharing the file.
- **`strict: true`: block.** The dump refuses to start while any field is not reviewed. The error lists the fields that need a decision. Use this for every export that is shared, for example with another team, a staging environment, or a vendor.

```yaml
vagabit_subset:
    options:
        strict: false              # default for all dumps: warn only
    dumps:
        local_debug:
            entities: [App\Entity\Customer]
            anonymization: gdpr
        public_customers:
            entities: [App\Entity\Customer]
            anonymization: gdpr
            options:
                strict: true       # shared export: every field must be reviewed
```

The check runs only when files are written. `--dry-run`, `--summary`, and the incremental `report` mode never fail on review issues. Anonymizing or exporting a full database always behaves as `strict: true`.

### Classify every field

Each profile field must have a Doctrine type and exactly one of these classifications:

- An anonymization strategy, such as `hmac` or `fixed`: the field was reviewed and is replaced.
- `keep: true`: the field was reviewed and may stay unchanged.
- `rule: ~`: the field is not reviewed yet. This is a placeholder, usually written by the [scan command](#scan-review-and-merge-profile-changes).

Identifiers and owning foreign-key fields are treated as kept automatically. A field marked `rule: ~`, a field missing from the profile, or a field whose type changed is reported for review, as a warning or as an error depending on `strict`.

### Where to write a profile: inline or in files

A profile can live in one of two places. Both define the same thing; only the layout differs.

- **Inline:** inside the bundle configuration file, usually `config/packages/vagabit_subset.yaml`, under the `anonymization_profiles` key. Everything is in one file. This works well for a few small entities.
- **In files:** one YAML file per entity, in a directory that you enable with the `config_dir` option. This works well when profiles grow large: each entity has its own short file, a schema change touches only one file, and pull requests are easier to review. This layout needs the `symfony/yaml` package.

The following two examples define the same `gdpr` profile.

#### Inline profile

```yaml
# config/packages/vagabit_subset.yaml
vagabit_subset:
    anonymization_profiles:
        gdpr:
            entities:
                App\Entity\Customer:
                    id: { type: integer, keep: true }
                    email: { type: string, strategy: hmac, length: 16 }
                    status: { type: string, keep: true }
                    phone: { type: string, rule: ~ }
    dumps:
        public_customers:
            entities: [App\Entity\Customer]
            anonymization: gdpr
            options:
                strict: true
```

#### Profile in files with `config_dir`

First, set `config_dir` in the bundle configuration. Directory loading stays disabled until you set it:

```yaml
# config/packages/vagabit_subset.yaml
vagabit_subset:
    config_dir: '%kernel.project_dir%/config/subset'
```

The bundle then reads this layout:

```text
config/subset/
├── anonymization/
│   └── gdpr/                  # one directory per profile; the name is the profile name
│       ├── Customer.yaml      # one file per entity
│       ├── Order.yaml
│       └── tables.yaml        # optional: unmapped columns of mapped tables
└── dumps/
    └── public_customers.yaml  # optional: one file per dump; the file name is the dump name
```

Each entity file names the entity and lists its fields:

```yaml
# config/subset/anonymization/gdpr/Customer.yaml
entity: App\Entity\Customer
fields:
    id: { type: integer, keep: true }
    email: { type: string, strategy: hmac, length: 16 }
    status: { type: string, keep: true }
    phone: { type: string, rule: ~ }
```

A dump can stay in `config/packages/vagabit_subset.yaml`, or it can be moved to `dumps/`. A dump file contains the same keys as an entry under `vagabit_subset.dumps`, without the dump name:

```yaml
# config/subset/dumps/public_customers.yaml
entities: [App\Entity\Customer]
anonymization: gdpr
options:
    strict: true
```

A dump name cannot be defined both in `dumps/` and in the bundle configuration. An entity cannot appear in the same profile both inline and in a file. Files ending in `.pending.yaml` are review drafts written by the scan command and are never loaded as active rules.

Unmapped columns on mapped entity tables can be listed in `anonymization/<profile>/tables.yaml`. Table rules support `fixed`, `null`, `hmac`, `keep: true`, or `rule: ~`. Profiles do not anonymize or validate rows from fully unmapped tables. Set `dump_unmapped_columns: false` if you do not want unmapped columns from mapped tables in the export.

### Understand plain-export protection

A **plain export** is an export where no value is changed. The bundle tries to make sure this only happens on purpose, never because someone forgot to write a rule. Two mechanisms work together:

- **Profile review.** Profile rules take precedence over global anonymization rules. In a profile, `keep: true` means "someone looked at this field and it may stay unchanged". `rule: ~` or a missing field means the review is not finished. With `strict: true`, the dump refuses to start until every field has a decision; with `strict: false`, it only warns (see [above](#choose-how-review-issues-are-handled-strict-false-or-strict-true)).
- **Plain-export guard.** A dump with `anonymization: none` asks for a completely plain export. It is refused unless the dump sets `allow_plain: true` or the command receives `--allow-plain`. The same guard applies when you anonymize or export a full database.

The guard only applies when files are actually written. `--summary`, `--dry-run` and the incremental `report` mode work without the opt-in, so you can always preview what a dump would contain.

#### Example: when a plain export is acceptable

Some data contains nothing personal, for example a product catalog or a list of countries used as reference data. A plain export is fine here, so the dump says so explicitly:

```yaml
vagabit_subset:
    options:
        strict: true
    dumps:
        catalog:
            entities: [App\Entity\Product, App\Entity\Country]
            anonymization: none
            allow_plain: true      # reviewed: these tables contain no personal data
        public_customers:
            entities: [App\Entity\Customer]
            anonymization: gdpr    # personal data: always goes through the profile
```

Without `allow_plain: true`, `bin/console vagabit:subset:dump catalog` stops with an error that asks you to confirm the plain export. Use `--allow-plain` on the command line for a one-off export, for example a dump you only use on your own machine. Prefer `allow_plain: true` in configuration when the decision is permanent, because it is visible in code review.

#### A typical lifecycle

Suppose a developer adds a `birthDate` field to `Customer` in a new feature branch:

1. **The schema changes.** The `gdpr` profile does not mention `birthDate` yet, so the field has no decision.
2. **The check fails.** `bin/console vagabit:subset:anonymization:scan public_customers --check` reports the new field and exits with a failure status. With `strict: true`, `vagabit:subset:dump public_customers` also refuses to start. The new value cannot leave the database unchanged by accident.
3. **A pending file is written.** `bin/console vagabit:subset:anonymization:scan public_customers --target=dir --write` writes the new field to `config/subset/anonymization/gdpr/Customer.pending.yaml`, next to the profile file, with `rule: ~`. The active profile is not changed.
4. **Someone decides.** In the pending file, the developer, or whoever is responsible for data protection, chooses a rule, for example `birthDate: { type: date_immutable, strategy: null }`, or `keep: true` if the value may be shared.
5. **The decision is merged.** `bin/console vagabit:subset:anonymization:scan public_customers --target=dir --merge` moves the reviewed field into the profile. The change to `config/subset/anonymization/gdpr/Customer.yaml` is committed and reviewed like any other code.
6. **Exports work again.** The check passes and the dump uses the new rule.

An incomplete profile reports the field that needs a decision. Example output (abridged; the path is shortened):

```text
Anonymization profile "gdpr" is not valid for dump "public_customers" (1 entities, 1 issues)
App\Entity\Customer (config/subset/anonymization/gdpr/Customer.yaml)
  + birthDate       date_immutable       new field, not classified

Fix: run  bin/console vagabit:subset:anonymization:scan public_customers --write
     then review the generated pending files.
```

After every field has a decision, the check passes. Example output:

```text
Anonymization profile "gdpr" is valid for dump "public_customers" (1 entities, 0 issues)
```

When a merge leaves a field marked `rule: ~`, it reports the profile update and the pending file that still needs review. Example output:

```text
Merged: config/subset/anonymization/gdpr/Customer.yaml
[WARNING] Pending review remains: config/subset/anonymization/gdpr/Customer.pending.yaml
```

The same steps apply when a field changes type, because a type change can change what the value contains.

#### Protect the profile in continuous integration

Run the check on every pull request so that a schema change cannot be merged without a decision for its fields. The `github` format shows each problem as an annotation in the pull request:

```yaml
# .github/workflows/anonymization.yaml
name: Anonymization profile
on: [pull_request]

jobs:
    check:
        runs-on: ubuntu-latest
        steps:
            - uses: actions/checkout@v4
            - uses: shivammathur/setup-php@v2
              with:
                  php-version: '8.3'
            - run: composer install --no-interaction --no-progress
            - run: bin/console vagabit:subset:anonymization:scan public_customers --check --format=github
```

The scan reads only Doctrine mapping information, not rows, so the job does not need a copy of your data. Your application still needs to start, so it must be able to build its Doctrine configuration in CI.

With `--format=github`, an unclassified field is emitted as a pull-request annotation. Example output (abridged; the path is shortened):

```text
::error file="config/subset/anonymization/gdpr/Customer.yaml" title="+ App\Entity\Customer%3A%3AbirthDate"::new field%2C not classified
```

The GitHub format also reports a merge that leaves pending review as a warning annotation. Example output (abridged; the path is shortened):

```text
::warning file="config/subset/anonymization/gdpr/Customer.pending.yaml"::Pending anonymization review remains.
```

Some advice for CI:

- **Name the dumps that use a profile.** Without dump names, the scan checks every dump and fails on dumps that have no profile, such as `catalog` above.
- **Never pass `--allow-plain` in automated jobs.** If a scheduled job needs a plain dump, put `allow_plain: true` in that dump's configuration, so the decision is reviewed with the code.
- **Turn on `strict: true` for dumps that are shared.** The CI check then protects the pull request, and strict mode protects the export itself, even if someone runs it from a branch that skipped CI.

### Scan, review, and merge profile changes

Use the scan command to create a profile, identify schema changes, and check changes in continuous integration (CI):

```bash
bin/console vagabit:subset:anonymization:scan public_customers --profile=gdpr --target=dir --write
bin/console vagabit:subset:anonymization:scan public_customers --check --format=json
bin/console vagabit:subset:anonymization:scan public_customers --check --format=github
bin/console vagabit:subset:anonymization:scan public_customers --target=dir --merge
```

The scan uses Doctrine metadata to find fields; it does not read entity rows. Without `--write`, it prints the files it would create. A new profile marks fields that need a decision with `rule: ~`. For an existing profile, new or changed fields are written to `*.pending.yaml` files. Review each pending field, choose a strategy or `keep: true`, then run `--merge` to apply the reviewed changes. Pending files are not loaded as active rules.

Use `--target=dir` for profile files under `config_dir`; `--target=config` writes configuration under `config/packages`. `--check` only validates and exits with a failure status when issues remain. Use `--format=json` or `--format=github` for CI output. Run one of `--write`, `--check`, or `--merge` at a time.