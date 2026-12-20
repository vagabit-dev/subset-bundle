# Work with dumps programmatically

YAML is a clear place to maintain most dump settings. You can also use those configured dumps from application code, or provide dump definitions in PHP for rules that are easier to express there. Inject the bundle services into your own Symfony service.

```php
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;

final class OrderExportService
{
    public function __construct(
        private DumpRegistry $dumps,
        private SubsetDumper $dumper,
        private SubsetDeleter $deleter,
        private SubsetImporter $importer,
    ) {
    }

    public function previewOrders(): void
    {
        $dump = $this->dumps->get('customer_orders');
        $preview = $this->dumper->dump($dump, dryRun: true);

        // Show the preview's record count and warnings for review.
    }

    public function exportOrders(): void
    {
        $dump = $this->dumps->get('customer_orders');
        $result = $this->dumper->dump($dump);
        foreach ($result->outputs as $format => $path) {
            // Store or report the output path for the application.
        }
        foreach ($result->warnings as $warning) {
            // Show warnings to the person requesting the export.
        }
    }

    public function importOrders(): void
    {
        $dump = $this->dumps->get('customer_orders');
        $importResult = $this->importer->import($dump);
        // $importResult->statementCount reports the statements executed.
    }

    public function previewDelete(): void
    {
        $dump = $this->dumps->get('customer_orders');
        $result = $this->deleter->delete($dump, dryRun: true);
        // $result->recordCount reports the selected record count.
    }
}
```

`DumpRegistry::get()` returns one named YAML- or PHP-defined dump; `all()` returns every registered dump keyed by name. `SubsetDumper::dump()` returns a `DumpResult` with the record count, output paths, and warnings. Its `dryRun: true` option collects and validates the selection without writing files or invoking exporters. A real dump writes files, but does not update the source database.

`SubsetDeleter::delete()` removes the selected records from the configured database. Use `dryRun: true` first to inspect the count and warnings. Code calls do not ask for confirmation, so perform your own checks before a real deletion. `SubsetImporter::import()` loads the SQL export through the database connection configured for that dump; use it only after confirming the target connection. See [import and delete](import-and-delete.md) for foreign-key behavior.

## Define dumps in PHP

For settings that need to be created in code, implement `DumpProviderInterface` and return `DumpConfig` objects from `getDumps()`:

```php
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpProviderInterface;
use Vagabit\SubsetBundle\Config\EntitySelection;

final class FixtureDumps implements DumpProviderInterface
{
    public function getDumps(): iterable
    {
        yield new DumpConfig(
            name: 'recent-orders',
            entityManager: 'default',
            entities: [
                new EntitySelection(
                    \App\Entity\PurchaseOrder::class,
                    where: ['status' => 'paid'],
                    limit: 100,
                ),
            ],
            outputDirectory: dirname(__DIR__).'/var/subsets',
        );
    }
}
```

Register the provider as a Symfony service. Bundle service autoconfiguration tags it automatically. Set an output directory or file for code-defined dumps; do not assume the global YAML destination is applied to a provider-defined dump. For every configuration option, see the [configuration reference](reference.md).