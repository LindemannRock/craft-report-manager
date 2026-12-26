# Custom Data Sources

A **data source** supplies the entities and records that reports export. Report Manager ships with Formie, Craft Entries, and Craft Categories — but any plugin or module can register its own (Craft users, assets, Commerce orders, log data, etc.).

A custom data source means: implement `DataSourceInterface`, then register it via the `registerDataSources` event.

## Implementing the Interface

Extend `BaseDataSource` rather than implementing `DataSourceInterface` from scratch — it provides sensible defaults for capabilities and UI labels, so you only override what your source needs.

```php
<?php

namespace mymodule\datasources;

use lindemannrock\reportmanager\datasources\BaseDataSource;

class OrdersDataSource extends BaseDataSource
{
    public static function handle(): string
    {
        return 'commerce-orders';
    }

    public static function displayName(): string
    {
        return 'Commerce Orders';
    }

    public static function description(): string
    {
        return 'Generate reports from Craft Commerce orders';
    }

    public static function isAvailable(): bool
    {
        return \Craft::$app->plugins->isPluginEnabled('commerce');
    }

    public function getAvailableEntities(): array
    {
        // Return the selectable "entities" — e.g. order statuses
    }

    public function getEntityFields(int $entityId): array
    {
        // Return the exportable fields for an entity
    }

    public function getRecords(int $entityId, array $options = []): array
    {
        // Apply $options['limit'] and $options['offset'] with stable ordering
    }

    public function exportToArray(int $entityId, array $fieldHandles = [], array $options = []): array
    {
        // Return only the requested window of rows, plus stable headers
    }
}
```

## Interface Reference

`lindemannrock\reportmanager\datasources\DataSourceInterface`

### Static metadata

| Method | Returns | Purpose |
|--------|---------|---------|
| `handle()` | `string` | Unique source identifier |
| `displayName()` | `string` | Human-readable name |
| `description()` | `string` | Short description |
| `uiLabels()` | `array` | Source-specific UI strings (entity singular/plural, selection labels, empty-state messages, date-filter info, etc.) |
| `capabilities()` | `array` | Capability flags — see below |
| `dateFieldOptions()` | `array` | Options for the report's "Filter by date" select @since(5.4.0) |
| `defaultDateField()` | `string` | Default date field @since(5.4.0) |
| `iconUrl()` | `?string` | Optional icon URL |
| `isAvailable()` | `bool` | Whether the source can be used (e.g. a required plugin is installed) |

### Instance methods

| Method | Returns | Purpose |
|--------|---------|---------|
| `getAvailableEntities()` | `array` | The selectable entities |
| `getEntity(int $entityId)` | `?array` | One entity |
| `getEntityFields(int $entityId)` | `array` | Exportable fields for an entity |
| `getRecords(int $entityId, array $options = [])` | `array` | Records to export |
| `getRecordCount(int $entityId, array $options = [])` | `int` | Record count |
| `getAnalytics(int $entityId, string $dateRange = 'last30days')` | `array` | Analytics data |
| `getTrendData(int $entityId, string $dateRange = 'last30days')` | `array` | Trend data for charts |
| `exportToArray(int $entityId, array $fieldHandles = [], array $options = [])` | `array` | Rows shaped for export; must honor `limit` and `offset` with stable ordering |
| `getSettingsHtml()` | `?string` | Optional per-source settings UI |

### Capability flags

`capabilities()` returns a flag map. `BaseDataSource` defaults all of these to `true`:

```php
[
    'fields'         => true, // field selection
    'dateRanges'     => true, // date-range filtering
    'analytics'      => true, // analytics + trend data
    'combinedExport' => true, // merge entities into one file
    'siteFiltering'  => true, // limit to specific sites
    'scheduling'     => true, // schedulable
]
```

Override `capabilities()` to turn off anything your source doesn't support — the report UI adapts accordingly.

## Bounded export contract

Existing custom data sources keep the single-job export path for CSV, JSON, and XLSX. Within that job, Report Manager writes incrementally: it calls `getRecordCount()` once, then repeatedly calls `exportToArray()` with `limit` and `offset` options. Custom sources must apply both options using a deterministic order and return no more than the requested limit. The `headers` array must remain identical for every window of the same export.

This contract applies to separate and combined reports. A source that returns more rows than requested fails with a controlled error so Report Manager cannot silently duplicate data or retain an unbounded result.

The built-in Formie, Entries, and Categories sources use a separate, explicit continuation capability with shared Report Manager orchestration. Merely registering a custom source, or subclassing a built-in source, does not opt it into resumable execution. The existing interface and paging contract above remain supported without changes to custom integrations.

### Numeric values

`BaseDataSource::formatExportValue()` converts finite floats to decimal text that converts back to the same PHP value. This also applies to values inside arrays. If the number of decimal places matters, supply a string such as `'12.50'`. The formatter leaves that text intact.

If you return native floats, standard CSV exports write decimal text that converts back to the same value, sometimes in scientific notation. JSON keeps numbers numeric, so a whole value like `1.0` may appear as `1`. Return strings for identifiers like `'00123'` or fixed decimal places. CSV still protects text that could run as a spreadsheet formula. Neither format accepts `INF` or `NAN` as numbers.

If a host locks PHP’s `serialize_precision` below 17 and prevents round-trip mode (`-1`), standard JSON exports check numbers inside arrays and plain `stdClass` objects before writing a row. A value that would round causes the export to fail. On these hosts, return plain data for JSON cells. Report Manager rejects other object types before calling custom serializers because it cannot verify the numbers they would produce.

Resumable exports preserve floats, including `0.0` and `1.0`, in encrypted work between queue steps. Standard CSV and JSON exports check the number of rows actually supplied against the rows written before handing the temporary file to storage. A selected record that disappears before your source reads it can still be omitted. Check XLSX output with your intended reader before relying on high-precision calculations.

### Column labels and identity

Field labels are allowed to repeat. Report Manager keeps the first label unchanged and gives later columns a stable field-handle suffix, such as `Total` and `Total (netTotal)`. In a combined export, the source-identifying column is reserved first, so a field with the same label is also given its handle suffix instead of replacing that column.

Keep each field's `handle` stable and unique within an entity. Report Manager uses the pair of label and handle to build one column plan for the whole combined export, then applies that same plan to every bounded window. Unique labels remain unchanged.

## Registering the Source

```php
use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
use lindemannrock\reportmanager\services\DataSourcesService;
use yii\base\Event;

Event::on(
    DataSourcesService::class,
    DataSourcesService::EVENT_REGISTER_DATA_SOURCES,
    function(RegisterDataSourcesEvent $event) {
        $event->register('commerce-orders', 'Commerce Orders', OrdersDataSource::class);
    }
);
```

Once registered and `isAvailable()`, your source appears in the **Data Source** dropdown when creating a report.

> [!NOTE]
> For pushing arbitrary data through Report Manager's export queue **without** modelling it as a report, use a [Queued Export Provider](queued-export-providers.md) instead.
