# Queued Export Providers

@since(5.3.0)

A **queued export provider** lets another plugin push arbitrary data through Report Manager's export pipeline — its queue, progress tracking, status, storage, retention, and download flow — **without** modelling that data as a Report Manager report.

Use this when your plugin already knows what it wants to export (say, an analytics table or a multi-sheet workbook) and just wants Report Manager to handle generating, storing, and serving the file.

> [!NOTE]
> If instead you want users to *define and schedule* reports against your data in Report Manager's UI, build a [Custom Data Source](data-sources.md).

## How It Works

1. Your plugin registers a provider and calls `ExportService::createQueuedExport()` with a payload.
2. Report Manager creates and returns a pending export record. This first step does not queue a job.
3. Your plugin passes that record to `ExportService::queueExportGeneration()`.
4. When the single generation job runs, it calls your provider's `generate()`, passing a `QueuedExportContext`.
5. Your provider returns a `QueuedExportResult` — a table, a multi-sheet workbook, or a set of files.
6. Report Manager writes the file(s) to storage and the export becomes downloadable, with its own status and progress.

## Implementing a Provider

Extend `BaseQueuedExportProvider` for defaults (`isAvailable() → true`, `supportedFormats() → ['csv', 'json', 'xlsx']`, a `{handle}_{timestamp}.{ext}` filename, and no custom permissions).

```php
<?php

namespace mymodule\export;

use lindemannrock\reportmanager\export\BaseQueuedExportProvider;
use lindemannrock\reportmanager\export\QueuedExportContext;
use lindemannrock\reportmanager\export\QueuedExportResult;

class AnalyticsProvider extends BaseQueuedExportProvider
{
    public static function handle(): string
    {
        return 'my-analytics';
    }

    public static function displayName(): string
    {
        return 'My Analytics Export';
    }

    public function generate(array $payload, QueuedExportContext $context): QueuedExportResult
    {
        $context->updateProgress(10, 'Querying data…');

        $headers = ['Date', 'Visits'];
        $rows = [
            ['2026-06-01', 120],
            ['2026-06-02', 98],
        ];

        $context->updateProgress(100, 'Done');

        return QueuedExportResult::table($headers, $rows);
    }
}
```

## Interface Reference

`lindemannrock\reportmanager\export\QueuedExportProviderInterface`

| Method | Returns | Default (BaseQueuedExportProvider) | Purpose |
|--------|---------|-----------------------------------|---------|
| `handle()` *(static)* | `string` | — | Unique provider identifier |
| `displayName()` *(static)* | `string` | — | Human-readable name |
| `isAvailable()` *(static)* | `bool` | `true` | Whether the provider can be used |
| `supportedFormats()` *(static)* | `array` | `['csv', 'json', 'xlsx']` | Formats the provider can produce |
| `normalizePayload(array $payload)` | `array` | passthrough | Validate/normalize the payload |
| `getExportName(array $payload)` | `string` | `displayName()` | Display name for the export record |
| `getFilename(array $payload, string $format)` | `string` | `{handle}_{timestamp}.{ext}` | Output filename |
| `getPermissions(array $payload)` | `array` | `[]` | Per-operation permission overrides — see below |
| `generate(array $payload, QueuedExportContext $context)` | `QueuedExportResult` | — | Produce the export |

### Provider permissions

`getPermissions()` may return `status` and/or `download` keys mapping to Craft permission strings. When set, Report Manager uses **your** plugin's permissions to gate polling the export's status and downloading it. When omitted, it falls back to Report Manager's own `manageExports` / `downloadExports`.

```php
public function getPermissions(array $payload): array
{
    return [
        'status'   => 'myPlugin:viewAnalytics',
        'download' => 'myPlugin:downloadAnalytics',
    ];
}
```

## QueuedExportContext

Passed to `generate()`:

| Method | Purpose |
|--------|---------|
| `getExport()` | The `ExportRecord` being generated |
| `getFormat()` | The requested format string |
| `updateProgress(int $progress, ?string $message = null)` | Report progress (0–100) and an optional message, shown live on the export detail page |

## QueuedExportResult

Build the result with one of three static constructors:

| Constructor | Result | Output |
|-------------|--------|--------|
| `QueuedExportResult::table($headers, $rows, $recordCount = null, $warnings = [])` | Single table | CSV, JSON, or XLSX |
| `QueuedExportResult::workbook($sheets, $recordCount = null, $warnings = [])` | Multi-sheet workbook | XLSX |
| `QueuedExportResult::files($files, $recordCount = null, $warnings = [])` | Multiple files | ZIP |

**Shapes:**

- **table** — `$headers` is a list of column names; `$rows` is a list of value arrays.
- **workbook** — each sheet is `['name' => ..., 'headers' => [...], 'rows' => [...]]`.
- **files** — each entry is `['filename' => ..., 'contents' => ...]` **or** `['filename' => ..., 'path' => ...]` (read from disk). The set is zipped.

`$warnings` are non-fatal messages surfaced on the export detail page.

For `workbook()`, the worker saves a private XLSX file and checks the ZIP structure, member lengths and checksums. It looks for the workbook and a nonempty worksheet for every sheet it created, then reads the complete file before sending it to storage. A failed check marks the export **Failed** and leaves no download. You can still pass a business count in `$recordCount`. If you omit it, Report Manager adds up the data rows across sheets.

Table headers may repeat. Report Manager preserves the first occurrence and gives later occurrences stable ordinal suffixes (`Total`, `Total (2)`, `Total (3)`) before writing CSV, JSON, or XLSX, so every positional row value remains represented. Unique headers are not changed.

> [!NOTE]
> ZIP (from `files()`) is only available through this provider path — it is **not** a format users can pick in the report/export UI, which offers CSV, Excel, and JSON only.

## Registering the Provider

```php
use lindemannrock\reportmanager\events\RegisterQueuedExportProvidersEvent;
use lindemannrock\reportmanager\services\QueuedExportProvidersService;
use yii\base\Event;

Event::on(
    QueuedExportProvidersService::class,
    QueuedExportProvidersService::EVENT_REGISTER_QUEUED_EXPORT_PROVIDERS,
    function(RegisterQueuedExportProvidersEvent $event) {
        $event->register('my-analytics', 'My Analytics Export', AnalyticsProvider::class);
    }
);
```

## Triggering an Export

Return JSON-compatible values from `normalizePayload()`. New records preserve finite numbers in nested arrays when the queue worker loads the payload. Use strings for identifiers and fixed decimal text such as `'00123'` or `'12.50'`. Your choice of output format can still affect how the result displays.

If the payload contains an invalid number such as `INF`, or PHP cannot encode it accurately, `createQueuedExport()` throws before saving a pending record. Correct the input or PHP configuration before retrying.

From your plugin, create the export record and submit that exact record for generation:

```php
use lindemannrock\reportmanager\ReportManager;

$exports = ReportManager::getInstance()->exports;
$export = $exports->createQueuedExport(
    'my-analytics',   // provider handle
    'xlsx',           // format (must be in supportedFormats())
    $payload,         // arbitrary data your provider understands
    [],               // options
);

if (!$exports->queueExportGeneration($export)) {
    // The export record is already Failed with an actionable error message.
}
```

@since(5.6.0) `queueExportGeneration()` creates exactly one correctly routed generation job. A queue push only succeeds when Craft returns a job ID. If the queue rejects the job or throws, the method returns `false` and marks the export **Failed** with a completion time and an actionable error. Do not also push `GenerateExportJob` yourself, or the export will have duplicate jobs.

`createQueuedExport()` remains record-only for backward compatibility. Calling it without the explicit admission step leaves the export pending and creates no job.

The provider-owned filename remains the name users receive when they download the export. Report Manager independently assigns each newly created export record a unique storage object key, so two new exports may safely use the same display filename without sharing or overwriting a local file or volume object.
