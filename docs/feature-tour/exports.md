# Exports

An **export** is a single generated file produced from a report (or a scheduled run). Every generation is recorded — its format, record count, file size, status, what triggered it, and the exact date range it covered — so you can re-download files and audit what was produced.

## Export Formats

| Format           | Notes                                                                                                         |
| ---------------- | ------------------------------------------------------------------------------------------------------------- |
| **CSV**          | Configurable delimiter, enclosure, and an optional UTF-8 BOM for Excel compatibility.                         |
| **Excel (XLSX)** | Native spreadsheet output. Combined exports include a source column that identifies each contributing entity. |
| **JSON**         | Structured output for programmatic consumption.                                                               |

Which formats are offered is controlled by the CSV / JSON / Excel toggles in **Settings → Interface**. The pre-selected format for new reports is set by **Default Export Format** in **Settings → Export**.

### Reading a standard Excel report

Each submission occupies one row. Phone numbers, leading zeros and other answers supplied as text stay text, even when they start with `=`. The first row stays frozen. Columns fit the headings and values, with two characters of padding and widths between 10 and 60. Long text wraps.

After 1,048,575 records, the next sheet starts with data in row 1. Use the original column order. The same rule applies separately to **Details**, which appears after the report sheets only when a value needs special handling. If your report is already named Details, look for **Details 2**.

**Reassemble a long answer** by matching a reference such as `[Details S2 R17 F4]` to the rows on that tab.

1. Find source 2, record 17 and field 4. These numbers identify the source in export order, the record across all report sheets and the column counting from the left, including the source column in a combined report. They apply only to this download. The address `1!D18` means sheet 1, cell D18 in the original file.
2. Read the **Text** rows in part order (`i`) and check you have every part from 1 through the total (`n`). Include any continuation sheets.
3. Join the last column exactly as written, without trimming or adding spaces or line breaks. This restores the report text, including the separators in a Formie Table or Repeater. The original nested submission structure is available in Formie.

A **Header** row uses `S0 R0` with the original column number. A **Title** row uses `S0 R0 F0` and preserves the name of a tab that Excel could not use. Look for the report under **Export** in that case. A literal answer that looks like a reference has its own entry. Always match the position before following a reference. On older queued jobs with indistinguishable source names, `S0` on a data row points to that record’s source in column A.

**Before sorting or totaling**, check Details for exact numbers stored as text. A native number stays numeric when Excel can represent it exactly within its range and 15 significant digits. Otherwise the original cell holds round-trip text and Details lists its address and value. Excel sorts those cells as text and skips them in a range passed to `SUM`. Use a tool that supports the required precision for calculations. Converting the column to Excel numbers can round the values.

See [Excel export troubleshooting](../resources/troubleshooting.md#a-standard-excel-export-fails) for limits and storage requirements.

Entry and Category Number fields export as text. For example, a value of `123456.78` stays `123456.78` even when PHP normally displays fewer digits. The export uses the value Craft returns, so a field displayed as `12.50` may appear as `12.5`. CSV readers can apply their own formatting when they open the file.

## How Generation Works

Saved reports and scheduled runs use Craft’s **queue**. Quick Export uses the queue by default. Here’s how a queued export runs.

1. You trigger a report (**Generate Now**) or a scheduled run fires.
2. Report Manager creates a **pending** export record and queues a job.
3. A queue worker picks it up; the record moves to **processing** with a live progress percentage.
4. Report Manager finishes the file and removes its working data, then marks the record **completed**. If automatic recovery is exhausted, the record becomes **failed** with an error message.

> [!TIP]
> Make sure a queue worker is running (`queue/listen`, or a cron-driven `queue/run`). Without it, exports stay **pending**.

### Process Immediately

For a small **Quick Export**, turn on **Process Immediately** to generate the file during the web request. Keep the switch off for large exports so a web request timeout won’t interrupt generation.

With **Separate Files**, each file runs independently. Check the success and failure counts on the Exports page before retrying. With **Combined File**, one file covers all selected sources. If someone deletes the pending export before generation starts, you’ll return to the list with an error.

Once generation starts, deletion waits up to five seconds for that export. If it’s still busy, [retry deletion](../resources/troubleshooting.md#an-export-cannot-be-deleted) after generation finishes.

### Large built-in exports

Formie, Craft Entries, and Craft Categories share a resumable queue pipeline for both separate and combined CSV, JSON, and XLSX exports. A large export passes through several queue jobs: selecting records, generating bounded groups of rows, assembling the file, and cleaning up. Its export record stays **Processing** across those jobs; a completed queue job does not necessarily mean the download is ready.

In **Utilities → Queue Manager**, the percentage is for the **whole export**, not just the current job. Each continuation starts at the last saved percentage and updates while generating rows and assembling the file. The export detail page shows saved progress, so it can briefly trail the active queue job. A retried step starts from its last saved checkpoint. Progress reaches 100% only after publication and cleanup finish.

Each row-generation job handles at most 100 records and yields earlier after about 90 seconds. **Maximum Export Batch Size** remains an upper limit, not a promise that every job will process that many records. Selection and final assembly have their own execution budgets. No increase to the global queue timeout is required.

The export captures its column plan and date boundaries when generation begins, then captures the ordered record identities for each selected entity. Records added after that entity's selection are excluded. Records removed or no longer matching the filters are skipped; field values are read when each row is generated. This gives stable membership and ordering across workers, rather than a point-in-time snapshot of every field value.

Completed work is saved in the export's captured storage. An interrupted step can be retried up to three attempts, and replaying a committed step does not append duplicate rows. After a terminal failure, fix the cause and generate a new export. Existing custom data sources and queued export providers keep their current single-job behavior.

### Statuses

| Status         | Meaning                                                      |
| -------------- | ------------------------------------------------------------ |
| **Pending**    | Created, waiting to start                                      |
| **Processing** | Currently generating (shows a progress bar)                  |
| **Completed**  | File written and ready to download                           |
| **Failed**     | Generation failed — see the error message on the detail page |

## Where Files Are Stored

Exports are written either to the **local filesystem** (default: `@storage/report-manager/exports`) or to a **Craft asset volume**. Choose in **Settings → Export**. See [Configuration](../get-started/configuration.md#export-storage) for the storage rules.

Report Manager captures each export's effective storage when it creates the pending record, before its queue job runs. Local records keep their exact absolute path. Volume records keep the exact Craft volume UID and a wrapper-relative path such as `report-manager/exports/example-{record-uid}.csv`. Changing Export settings or `config/report-manager.php` later does not move or redirect an existing export, including one that is still pending in the queue.

Every newly created export gets a record-specific stored object key, even when two exports have the same filename. The filename shown in Report Manager—and supplied to the browser on download—does not change. Deleting or retaining either new export therefore targets only its own object. Completed exports created before this behavior keep their historical recorded paths exactly; Report Manager does not move or rename them.

For a volume record, Report Manager resolves the recorded UID for every later write, availability check, download, deletion, and retention run, then lets Craft apply that volume's current configured subpath. It never substitutes the currently selected volume or falls back to `exportPath`. If the recorded volume or its filesystem is unavailable, the operation fails with an actionable storage error and retries the same UID later, so restoring that exact volume restores access.

### When a download becomes available

Report Manager checks the stored size against the generated file before marking an export **Completed**. A resumable job checks again when it removes its working files. If a transfer stops or the volume cannot confirm the size, the download stays unavailable. An object you can see in the storage console may still be incomplete.

For a local path or Craft’s built-in Local filesystem, the worker writes a private file alongside the destination. It checks that file before renaming it and verifies the result. An interrupted retry can leave both the previous file and a temporary copy on disk.

On other volumes, an interrupted upload may have reached storage even if the worker received no response. A resumable job can reuse that object only if its bytes match the regenerated file. If the worker cannot confirm a match, [request a fresh export](../resources/troubleshooting.md#an-export-stops-at-99-or-the-stored-file-is-short). The new export has its own storage key.

### Running web and queue workers on different hosts

A web request can start an export, a queue worker can build it, and another web instance can serve the download. Configure all three to use the same database, a Craft mutex shared across workers, the same Craft security key and access to the same durable export storage. The mutex must hold for the entire operation. Drain older workers before deploying changes to export handling.

On a VPS or dedicated server, a persistent local directory works when every process sees the same absolute path and has the required access. Across hosts, mount that directory consistently or use a shared Craft volume. [Servd’s dedicated queue runner](https://servd.host/docs/dedicated-queue-runner) has its own filesystem.

Resumable exports keep encrypted working objects beside the final file. Keep the security key stable through generation and cleanup. Each worker needs space in Craft’s temporary directory for its own private attempt, including uncompressed worksheet data and the finished file. Keep temporary storage outside the web root, accessible only to trusted processes. Workers sharing a temporary directory need the same filesystem identity. Separate temporary directories are fine. A retry rebuilds the file from saved work even if the first worker’s temporary disk has disappeared.

If a worker stops abruptly, see [Recovering temporary files](../resources/troubleshooting.md#recovering-temporary-files) before removing any files.

Craft Cloud's application filesystem is ephemeral, so its local paths—and volumes backed by local filesystems—are not durable export storage. Use a volume with Craft Cloud's **Cloud** filesystem type; see Craft's [local filesystem guidance](https://craftcms.com/docs/cloud/assets.html#local). The Export settings page evaluates config-file overrides before showing its colored warning. A valid non-local filesystem suppresses only that warning; it does not certify a third-party filesystem as compatible with Craft Cloud. An unavailable-volume error is shown separately and is never classified as a local fallback or durable storage.

An export created before storage identity was recorded can remain **Unresolved storage** after an upgrade. Report Manager keeps that row listed and preserves every possible object: it does not call it missing, guess from current settings, scan volumes, move files, permit download or deletion, or remove it during retention. An administrator can assign a volume only after Craft's Volume wrapper proves the exact recorded object exists there and the row-to-volume match is unambiguous. See [Upgrading pre-release export storage records](../resources/troubleshooting.md#upgrading-pre-release-export-storage-records) for the additive SQL process.

## How Files Are Named

Files generated from a saved report begin with that report's unique handle, followed by the exported entity (or `combined`), the date-range selection, and the generation timestamp:

```text
{report-handle}-{entity-or-combined}-{date-range}-{YYYY-MM-DD-HHmmss}.{format}
```

For example:

```text
fpl-ar-combined-2024-07-25-to-2026-08-18-2026-08-18-150512.xlsx
fpl-en-combined-last-12-months-2026-08-18-143918.xlsx
```

Custom ranges include their exact available boundaries: `2024-07-25-to-2026-08-18`, `from-2024-07-25`, or `through-2026-08-18`. Named ranges use readable stable names such as `last-30-days`, `this-month`, `last-quarter`, or `all`.

Ad-hoc exports have no report handle, so they use the data-source handle as their prefix. Queued export providers continue to own their filenames and may supply a custom name.

If exported fields share a human-facing label, Report Manager keeps the first label and adds stable field-handle suffixes to later columns. Combined exports also reserve their source-identifying column before field headers are resolved. Provider-supplied tables use ordinal suffixes when headers repeat. Unique labels remain exactly as supplied in every format.

## Viewing & Downloading

There are two ways into the generated files:

- **Per report** — open a report and use the **Generated Files** tab, or **View Generated** from the Reports list. This lists just that report's exports.
- **Dashboard** — **Report Manager → Dashboard** shows every export across all reports, filterable by status, trigger type (manual / scheduled / API), and format.

![An export detail page showing status, file details, and the date range used](../images/exports-detail.webp)

Open any export to see its **detail page**: status, data source, entity, format, the date range used, captured storage location, file details (filename, records, size), timing (triggered by, created, started, completed), plus any warnings or error message. While an export is still pending or processing, the detail page shows a live progress bar that refreshes automatically. **Download** is available once the file is completed and present in its recorded storage.

Deleting a pending or processing built-in export first stops further continuation. If cleanup cannot finish, its failed record remains available for another deletion attempt. A busy worker can also make deletion retryable. Successful deletion removes the export’s working data as well as its final file.

Deleting an export removes its exact recorded local file or its exact wrapper-relative object on the recorded Craft volume, then removes the database record. If that location confirms the file is already absent, Report Manager can still remove the record. If the existence check or deletion fails—for example because storage is unavailable, read-only, or denied—the record and its captured storage identity remain in place for a later retry. Bulk deletion reports partial failures instead of treating the whole selection as deleted.

## Retention & Cleanup

Generated files don't accumulate forever. With **Auto Cleanup Exports** enabled, Report Manager maintains one daily cleanup chain in Craft's queue. Each successful occurrence routes every resolved export through its own captured storage identity and deletes exports older than the **Export Retention (Days)** value. An export counts as deleted only after its exact file was deleted or confirmed already absent and its database record was removed. Failed or uncertain storage operations preserve the record for retry, and unresolved legacy rows remain untouched. Set retention to `0` to keep everything. Configure both options in **Settings → Export** (see [Configuration](../get-started/configuration.md#cleanup--retention)).

The intended run remains the next daily boundary in Craft's configured timezone. Queue backends that limit long delays receive bounded handoff jobs of no more than 900 seconds until the target is close enough; those handoffs only carry the schedule forward and never delete exports. Native database queues and other backends without that limit keep the full delay. This scheduling behavior does not change where generated files are stored or how retention is calculated.
