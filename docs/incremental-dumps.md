# Export only changes

## Why use an incremental dump?

A regular subset dump exports the selected records and their dependencies. When the destination already has an earlier export, sending that whole selection again can be wasteful. An incremental run compares today's selection with a saved manifest and lets you export just new records, new and modified records, or a report without data rows.

![The current selection is compared with a saved manifest to identify new, modified, unchanged, and gone records](images/incremental.svg)

Choose a mode based on what the destination needs:

| You want... | Use | What it writes |
| --- | --- | --- |
| Only records the destination has not seen | `new` | New records. Modified records are reported, not exported as updates. |
| New records and updates to existing records | `changes` | New records and modified records, using inserts and identifier-based updates. |
| To inspect what changed before exporting | `report` | A change report only; no data rows and no manifest update. |

![Each mode writes a different set of rows and has a distinct effect on the saved manifest](images/incremental-modes.svg)

## Establish a baseline, then export a delta

The first full export is the baseline. When incremental tracking is enabled, an ordinary dump saves the manifest as well as exporting the full selection. Incremental tracking is enabled by default; without an incremental default mode, an ordinary dump remains a full export.

```bash
# Export the full selection and save its manifest.
bin/console vagabit:subset:dump customer_orders

# Later, export new and modified records since that baseline.
bin/console vagabit:subset:dump customer_orders --incremental=changes
```

By default, the manifest is `%kernel.project_dir%/var/subset/<dump>.manifest.json`. It is tied to the dump name, so use the same dump for the baseline and later runs. If there is no previous manifest, the bundle warns that every current record is new; the first incremental run therefore behaves like a new-record export. You can also use `--incremental-reset` with an incremental mode to deliberately treat every current record as new.

To make incremental behavior the default for a dump, configure its mode:

```yaml
vagabit_subset:
    dumps:
        customer_orders:
            incremental:
                default_mode: changes
```

With a default mode configured, a normal invocation uses that mode instead of making a full export. Keep the default unset when you want ordinary invocations to continue producing full exports.

## What each mode does

You can select a mode explicitly, or configure `incremental.default_mode` as above. A bare `--incremental` is equivalent to `--incremental=changes`.

```bash
bin/console vagabit:subset:dump customer_orders --incremental=new
bin/console vagabit:subset:dump customer_orders --incremental=changes
bin/console vagabit:subset:dump customer_orders --incremental=report
```

| Mode | Records written | Manifest after the run |
| --- | --- | --- |
| `new` | New records only. | Updated, but a modified record keeps its previous fingerprint and version. It remains classified as modified on later `new` runs until a run advances its stored entry. |
| `changes` | New records and modified records. Modified SQL rows are written as `UPDATE` statements; CSV writes them to `<table>.updates.csv`. | Updated to the current selection; gone records are no longer in it. |
| `report` | None. | Unchanged. |

Every explicit incremental mode writes `<dump>.changes.json` beside the output. The console also prints a `Changes: <dump>` table with `New`, `Modified`, `Unchanged`, and `Gone` counts for each entity. The JSON report contains `dump`, `mode`, and `generated_at`; its `changes` object contains per-record `statuses`, `counts_by_entity`, `keys_by_entity`, and `warnings`.

For example, the console table has this shape (counts depend on the selection):

```text
Changes: customer_orders

Entity                       New  Modified  Unchanged  Gone
App\Entity\PurchaseOrder     ...  ...       ...        ...
```

`--dry-run` with an incremental mode still plans and writes the change report, but writes no data export and does not update the manifest. `--no-manifest-update` also keeps the saved state unchanged while allowing the requested incremental export and report.

## How comparison works

![A full export saves a baseline manifest; a later incremental run compares the current selection and writes a delta with an updated manifest](images/incremental-lifecycle.svg)

1. **Collect the selection.** The bundle collects the full selected graph before planning the delta. This lets it discover new related records even when their parent is unchanged.
2. **Compare record keys.** A record not in the manifest is `new`; a record present in both is `unchanged` or `modified`; a previous record missing from today's selection is `gone`.
3. **Write the selected mode.** `new` and `changes` filter the collected graph to the rows in the mode table. `report` writes no data rows. SQL updates use the record's identifier columns in the `WHERE` clause; CSV puts updates in `<table>.updates.csv`.
4. **Save state when appropriate.** Full and data-writing incremental runs update the manifest unless `--no-manifest-update` is used. A report-only mode and a dry run never advance it.

The manifest is JSON with format version `1`, the dump name, `created_at`, a `config_hash`, and an `entries` object. Each entry stores the entity (`e`), fingerprint (`h`), and version (`v`) for a record key. The configuration hash helps detect when the selection, options, or effective anonymization configuration no longer matches the saved baseline.

## Choose change detection

By default, `hash` detection compares a fingerprint of normalized database values before anonymization. It uses rows already collected for the dump, so it adds no queries. Join-table and unmapped rows use hash detection.

For an entity with a mapped version field, choose `timestamp` to treat a different version as a change. Choose `both` when a change should require both a changed value hash and an advanced version. The version field can be numeric, semantic-version-like, a date, or another string; the bundle compares it using the corresponding numeric, version, date, or string comparison.

```yaml
vagabit_subset:
    dumps:
        customer_orders:
            entities:
                - class: App\Entity\PurchaseOrder
                  change_detection: both
                  version_field: updatedAt
```

Both `timestamp` and `both` require `version_field`. If the version does not advance, `both` does not classify the record as modified even if its hash changed.

## Read the result carefully

- **Gone records are not deleted.** They appear in the report and are omitted from the next manifest, but the dump does not generate delete statements. If the destination must mirror removals, handle deletion separately.
- **The target needs unchanged dependencies.** When applicable, the warning is `Some exported records depend on unchanged records omitted from the delta; the target must already contain those dependencies.` The target is expected to already contain them.
- **Configuration changes affect comparisons.** If the saved configuration hash differs, the warning is `The dump configuration differs from the previous manifest; gone-record results may be misleading.` Check the selection and configuration before acting on those results.
- **A missing baseline treats every current record as new.** The warning is `No previous manifest was found; every current record is classified as new.`
- **`new` does not send updates.** A modified record's previous manifest entry is retained, so it stays modified on subsequent `new` runs. Use `changes` when the destination needs its latest values.
- **Reset deliberately starts over.** `--incremental-reset` ignores the prior manifest for that run and classifies current records as new.

Incremental mode cannot be combined with `--delete`, `--summary`, `--check-cycles`, `--list`, or `--full`. See [work with a full database](full-database.md) for the separate full-database workflow.