# Export only changes

An incremental dump compares the current selection with a saved record of an earlier dump. This can reduce the amount of data sent to a database that already contains the earlier export.

The saved record is a **manifest**: a JSON file with record keys and fingerprints. By default, manifests are stored in `%kernel.project_dir%/var/subset/<dump>.manifest.json`. Incremental support is enabled by default, but an ordinary dump still exports the full selection unless you configure a default mode or pass `--incremental`.

## Choose a mode

```bash
bin/console vagabit:subset:dump customer_orders --incremental=new
bin/console vagabit:subset:dump customer_orders --incremental=changes
bin/console vagabit:subset:dump customer_orders --incremental=report
```

The modes are:

- `new`: export records that were not in the previous manifest. Modified records are reported but not exported as updates; their previous fingerprint stays in the manifest so they remain visible on later `new` runs.
- `changes`: export new records and updates for modified records. SQL uses `INSERT` and identifier-based `UPDATE` statements. CSV keeps new rows in `<table>.csv` and writes modified rows to `<table>.updates.csv`.
- `report`: write no data changes and do not update the manifest. Write a `<dump>.changes.json` report beside the output, with counts of new, modified, unchanged, and gone records.

Bare `--incremental` means `changes`. A dump can set `incremental.default_mode` to `new`, `changes`, or `report`; with no default, ordinary runs remain full exports. `--dry-run` with an incremental mode also writes the change report but no dump and no manifest update.

## Decide how a record changed

By default, the bundle hashes the normalized database values for each record before anonymization. This adds no queries because it uses the rows already collected. Join-table and unmapped rows use this hash comparison.

For an entity, choose `change_detection: timestamp` and a mapped `version_field` to compare a version field instead. Choose `both` to require both a changed value hash and an advanced version field. Both settings require `version_field`:

```yaml
dumps:
    customer_orders:
        entities:
            - class: App\Entity\PurchaseOrder
              change_detection: both
              version_field: updatedAt
```

## Know what the delta means

The bundle still collects the full selected graph before planning a delta. This ensures it can discover new children connected through unchanged records. Records no longer in the selection are reported as gone and removed from the next manifest, but the export does not generate delete statements. Dependencies already present at the target are omitted from the delta and may produce a warning; the target is expected to contain them already.

The manifest includes a hash of the dump's selection, options, and effective anonymization configuration. If these settings change, the bundle warns that gone-record results may be misleading. Use `--incremental-reset` with an incremental mode to ignore the old manifest and treat current records as new. Use `--no-manifest-update` when you do not want a run to advance the saved state. A report-only run never advances it.

Manifest files are written through a temporary file and rename, and the format version is checked when read. Applications that need a different store can replace the `ManifestStoreInterface` service with their own implementation.

![A previous manifest is compared with the current selection to produce a change report or delta](images/incremental.svg)