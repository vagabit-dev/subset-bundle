# Include related records

A database record often depends on other records. For example, an order line refers to its order, and the order refers to a customer. The bundle follows Doctrine relationships so the export can include the records needed by your selection.

![Seed records and the related records selected by dependency and reference rules](images/related-records.svg)

## Included dependencies

By default, the bundle follows an entity's owning to-one relationships. An **owning relationship** is the side that stores the foreign key. If a selected order line points to an order, the order is included. This continues recursively, and each record is written once.

## Many-to-many relationships

In a **many-to-many relationship**, each record on one side can be linked to many records on the other side. For example, an article can have many tags, and a tag can be used by many articles. The database stores these links in a separate **join table** (here `article_tag`) that has one row for each article–tag pair.

Doctrine maps the relationship on both entities, but only one side is the **owning side**: the one that controls the join table. The other side is the **inverse side** (the one with `mappedBy`):

```php
#[ORM\Entity]
class Article
{
    #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'articles')]
    private Collection $tags;      // owning side: controls article_tag
}

#[ORM\Entity]
class Tag
{
    #[ORM\ManyToMany(targetEntity: Article::class, mappedBy: 'tags')]
    private Collection $articles;  // inverse side
}
```

The `follow_many_to_many` option decides which of the two sides the bundle follows when it reaches one of these records:

![The three follow_many_to_many modes, starting from an article and from a tag](images/many-to-many.svg)

| Value | Starting from an article | Starting from a tag | When to use it |
|---|---|---|---|
| `both` (default) | Its tags and the matching `article_tag` rows are included. | The articles that use it and the matching `article_tag` rows are included. | You want every linked record, whichever side you start from. |
| `owning` | Its tags and the matching `article_tag` rows are included. | Only the tag is included; the articles that use it are not. | A popular record on the inverse side (such as a tag used by thousands of articles) would otherwise bring in too many records. |
| `none` | Only the article is included. | Only the tag is included. | Many-to-many links are not needed, or you want the smallest possible export. |

Keep in mind that the search continues from every newly included record. With `both`, starting from the tag PHP brings in articles #1 and #2; each of those articles then brings in its own tags, and so on. This is why `both` can grow quickly, and why `owning` is often a better starting point for large relationships.

Join table rows are only written when both linked records are part of the export, so the exported data never contains a link to a missing record.

Set the option for every dump, or for a single dump:

```yaml
vagabit_subset:
    options:
        follow_many_to_many: owning   # every dump
    dumps:
        articles:
            options:
                follow_many_to_many: none   # only this dump
            entities:
                - class: App\Entity\Article
                  ids: [1]
```

`true` and `false` are also accepted and mean `both` and `none`.

## Include records that point to a seed

The normal dependency direction follows a selected row to the rows it references. `referencing` adds rows that point back to a seed, such as order lines that point to a selected order:

```yaml
dumps:
    one_order:
        entities:
            - class: App\Entity\PurchaseOrder
              ids: [42]
              referencing:
                  - class: App\Entity\OrderLine
```

By default, each referencing entity must have an owning relationship to the seed. Use `referenced` to identify a related entity reached through an association path, or `property` to restrict which association on the referencing class must match. These are mapped association paths, with dots between fields. Set `follow_association: true` when you also want every association of each matched referencing record; this can greatly expand the selection.

## Discover incoming references automatically

`autodiscovery` looks for rows whose owning to-one relationship points to a selected row. Unlike an explicit `referencing` entry, it does not require you to name each referencing class.

```yaml
dumps:
    support_case:
        options:
            autodiscovery: true
            autodiscovery_depth: 2
            autodiscovery_exclude:
                - App\Entity\AuditLog
        entities:
            - class: App\Entity\Customer
              ids: [42]
```

The default depth is `1`: selected records are at depth `0`, and records found pointing to them are at depth `1`. A depth of `2` also looks for rows pointing to those newly found rows. Set the depth to `null` for unlimited reverse discovery. Only selected records and records found by reverse discovery are searched in this direction; forward dependencies are still included normally. Many-to-many reverse discovery is not part of this feature. Use `follow_many_to_many` for those links.

`autodiscovery_exclude` skips the listed classes and their subclasses during reverse discovery. An excluded class can still enter the export as a normal forward dependency. Explicit `referencing` entries continue to work when autodiscovery is enabled.

## Keep a broad selection manageable

`max_records` sets a safety ceiling for the entire collected graph, including join-table and unmapped rows. If the ceiling is exceeded, collection stops with counts by table; it does not silently export a partial graph.

Preview its size and reverse discovery with:

```bash
bin/console vagabit:subset:dump support_case --summary
```

Example output (abridged; names and counts depend on your selection):

```text
Summary: support_case

Entity / table                         Count
App\Entity\Address                    1
App\Entity\Country                    1
App\Entity\Customer                   1
App\Entity\OrderLine                  3
App\Entity\Payment                    1
App\Entity\PurchaseOrder              2

Reverse depth  Entity                    Count
0              App\Entity\Customer      1
1              App\Entity\PurchaseOrder 2
2              App\Entity\OrderLine    3
2              App\Entity\Payment      1

Discovered association (Class::field → Target)             Rows  Nullable
App\Entity\OrderLine::purchaseOrder → App\Entity\PurchaseOrder 3  No
App\Entity\Payment::purchaseOrder → App\Entity\PurchaseOrder   1  No

Cut off at depth limit
Association                                      Rows  Nullable
App\Entity\PaymentRefund::payment → App\Entity\Payment 1  No
Total records: 9; maximum reverse depth reached: 2; BFS levels: 3.
```

The reverse-depth table shows records found at each step of incoming-reference discovery. The `PaymentRefund` row is beyond the configured depth limit, so it was reported as cut off rather than added to the selection. Check whether a selection has a dependency cycle before exporting:

```bash
bin/console vagabit:subset:dump support_case --check-cycles
```

When there is no cycle, the command prints:

```text
[OK] No dependency cycles found in dump "support_case".
```

If it finds one, it prints the records and dependency direction. Example output (abridged, with placeholder keys; real reports use hashed record identifiers):

```text
[WARNING] Dump "support_case" contains 1 dependency cycle(s).

Cycle 1 (2 records)
App\Entity\RecordA:7a91…@record_a -> App\Entity\RecordB:1bc4…@record_b -> App\Entity\RecordA:7a91…@record_a
  "App\Entity\RecordA:7a91…@record_a" depends on "App\Entity\RecordB:1bc4…@record_b"
  "App\Entity\RecordB:1bc4…@record_b" depends on "App\Entity\RecordA:7a91…@record_a"
```

The cycle check reports cycles without writing an export. See [output](output.md) for foreign-key handling and [performance](performance.md) for ways to keep large selections manageable.