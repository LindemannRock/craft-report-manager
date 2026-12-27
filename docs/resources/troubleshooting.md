# Troubleshooting

Common issues and how to resolve them. If something isn't covered here, check the [plugin logs](logging.md) (**Report Manager → Logs**, when the Logging Library is installed).

## Why are some labels still in English after I select Bokmål?

Check that your account **Language** is Norwegian Bokmål. Changing the formatting locale alone leaves the interface language unchanged. If you use custom translations, check the [Bokmål override path](translations.md) for this plugin. Shared controls use `translations/nb/lindemannrock-base.php`.

## Earlier Formie 3 exports

If a Formie 3 Group contained a Password field, an earlier export of that Group may include a stored password hash. Treat those reports as sensitive. Restrict access to the files and download links, and ask your site administrator to review who received copies. Avoid pasting report contents into support requests.

Updating Report Manager leaves existing files and previously prepared queue rows unchanged. Have your administrator review in-progress exports before resuming them. Once the web server and queue workers run the updated code, start a new export and check the Group column before sharing it.

## A Formie export shows “Array” or an empty relationship cell

Earlier Formie 3 reports could show `Array` for each Table or Repeater row and leave related elements or uploads blank. Update Report Manager on the web server and queue workers, then start a fresh export. Downloading a completed export again gives you the original file.

If a relationship is still blank, check that Formie can retrieve the selected element on the submission’s site. For unusually long tables, [reassemble the exported answer](../feature-tour/exports.md#reading-a-standard-excel-report) or compare the JSON with the submission.

## An Agree column changed after an update

Check the field’s checked and unchecked labels in Formie 3. A saved decline used to look blank and a checked answer used to appear as `1`. Update import rules to accept the [current Agree values](../feature-tour/data-sources.md#formie) and regenerate reports from the saved submissions. You cannot distinguish a decline from an unanswered question using an old blank cell alone.

## A Craft switch, time or JSON value changed after an update

If your importer treated every blank Lightswitch as off, change it to read `0` as off and `1` as on. Leave blanks unmapped when the field is missing. Older files used the same blank for off and missing, so check the original Entry or Category before updating existing records.

Read Time columns as `H:i:s`, including midnight (`00:00:00`). Don’t use the date from an older Time cell to assign a calendar day. For JSON fields, compare the decoded cell with the saved value in Craft. Older exports could round a nested amount even when a separate Number column was correct.

Before switching versions, let active exports finish and pause new runs. Restart long-running workers on every host with the same version. Generate fresh reports for affected imports. Completed files and rows saved by earlier workers retain their original text. If you roll back, pause affected imports until you’ve checked the output again.

## An amount looks rounded or a numeric export keeps retrying

Compare the saved value in Craft with the raw CSV or JSON before opening it in a spreadsheet. A missing trailing zero can be a display difference. A changed amount, such as `123460` in place of `123456.78`, needs a fresh export.

After updating Report Manager, restart long-running queue workers on every host. Recreate affected exports from the original inputs. Existing files, saved provider payloads and rows already committed by older workers keep their original values.

If the problem continues, compare PHP’s `precision` and `serialize_precision` on the web and queue hosts. A locked, low `serialize_precision` can prevent Report Manager from writing a payload, a work part or a standard JSON file accurately. In that case the export can fail even if an earlier queue step succeeded. Ask your host to allow round-trip serialization (`serialize_precision=-1`). If a custom JSON export reports that it cannot verify object precision, ask the source developer to return plain arrays or `stdClass` objects and check the amounts inside them. Then generate a fresh export.

## An export stops at 99% or the stored file is short

Open the export details and check the recorded storage location. A worker can finish generating a file and still fail to store it. Changing the default location affects new exports only.

- **Local storage** — Check free space, quota and file size limits on both the worker and the destination. Confirm the worker can create a private file and rename it in the destination directory. Leave hidden `.rm-*.part` files in place for the export’s retry or deletion.
- **Craft volume** — Check the recorded volume’s subpath and the provider logs. Confirm that a newly written file is visible with the correct size. For Craft’s built-in Local filesystem, also check that public URLs are disabled.
- **After an interruption** — Let pending retries finish. If the export fails, keep the record and logs while you investigate. A previous upload can still exist. Avoid overwriting it or moving files by hand. Once storage is healthy, request a new export. Review retention before deleting the failed record, since deletion also targets its recorded file.

Updating workers leaves older completed files unchanged. If the downloaded byte count differs from the size in the export details, regenerate the export from its original source.

## A standard Excel export fails

Check the export details or ask an administrator to look up the export ID in the worker log. A location such as `sheet 1 cell B3` points to the second column of the second data row. A combined report adds a source column at the left.

- **A reference in place of an answer** — A 255-row Table or Repeater needs at least 254 line breaks. Excel allows 253 line feeds and 32,767 UTF-16 units per cell. An emoji can use two units. Longer answers and overlapping literal escapes such as `_x0041_x0042_` go on [Details](../feature-tour/exports.md#reading-a-standard-excel-report). Choose JSON if you need the projected answer in one string.
- **An unexpected total** — Check the affected addresses on Details. Excel ignores exact numbers stored as text when summing a range. Ask the source developer to check for nonfinite numbers, invalid text or values that must support calculations if generation stops.
- **A tab named Export** — Look for the Title entry on Details. Excel reserves `History`, restricts punctuation and limits names to 31 UTF-16 units. Outer apostrophes and escape sequences can also change the displayed name.
- **Incomplete workbook** — Check the worker’s temporary storage, quotas and write permissions, including when the destination is a volume. Allow space for private rows used to measure columns, uncompressed worksheets and the finished archive. Actual space depends on the answers. After fixing storage, start a fresh export.

Older files can contain a partial sheet, rounded numbers or changed line endings even if they open. Regenerate affected reports from the original records. Keep submission contents out of support requests.

## A provider workbook fails or an older XLSX won’t open

If you see “Unable to read the temporary provider workbook file,” check free space, disk quotas and file size limits for Craft’s temporary directory on the queue worker. The worker needs room for the whole workbook even when the destination is a volume. Check the worker log for ZIP or file read errors.

After correcting the problem, request a new export from the plugin that created it. Report Manager checks custom provider workbooks before sending them to storage. An older export marked **Completed** can still contain a truncated file. Updating the worker leaves existing downloads unchanged.

## A CSV ends mid-field or an export fails while writing a temporary file

Check the free space and quota for Craft’s temporary directory on the host that generated the export. Even when you save files to a volume, the worker needs enough local space for the complete file. Check the worker log for write, flush or close errors. A long response can span several lines in a CSV, so compare the last field with the original record using a CSV reader.

After freeing space, let a pending retry finish. If the export failed or an older download is incomplete, generate a fresh export. Standard CSV and JSON exports check the temporary file length before copying it to storage. If a new download is still short, compare its size with the recorded file size and check the destination volume and transfer logs.

## Exports stay "Pending" and never complete

**Quick checks:**

1. Is a queue worker running? Exports are generated by Craft's queue, not inline.
2. Run the queue manually to confirm: `php craft queue/run` (or `ddev craft queue/run`).
3. Check **Utilities → Queue Manager** for failed jobs.

**Fix:** Run a persistent queue worker — a `queue/listen` daemon or a cron-driven `queue/run`. See [Craft's queue documentation](https://craftcms.com/docs/5.x/system/queue.html). Until the queue runs, every export (manual or scheduled) sits at **Pending**.

If the export is already **Failed** with a message asking you to check the Craft queue configuration, the generation job was rejected before Report Manager could admit it. Repair the queue component or external queue connection, then generate the report or export again. The failed record is terminal and will not be generated later by a delayed proxy job.

## A large export fails with an "Allowed memory size exhausted" error

**Quick checks:**

1. Confirm Report Manager is version 5.5.2 or later. Earlier versions assembled the complete result and output file in PHP memory.
2. Check **Settings → Export → Maximum Export Batch Size**. Report Manager applies a 1,000-record safety ceiling; lower the setting to `500`, `250`, or `100` when each record contains especially heavy fields.
3. If you use a registered custom data source, confirm its `exportToArray()` implementation honors the supplied `limit` and `offset` options.
4. Generate a new export after updating the plugin or batch setting; a terminally failed export record is not restarted by retrying an old queue job.

**Fix:** Upgrade Report Manager and rerun the export. Standard Craft Entries, Craft Categories, Formie, and compatible custom-source exports are read in bounded groups and written incrementally for CSV, JSON, and XLSX files. This applies to both separate and combined exports, so raising PHP's memory limit should not be necessary.

Queued export providers have a separate contract: a provider that builds and returns a complete in-memory table or workbook remains responsible for bounding its own data preparation.

## A large export stops while "Processing"

For built-in Formie, Craft Entries, and Craft Categories, one export normally uses several queue jobs. The detail page stays **Processing** while selection, row generation, final assembly, and cleanup run. Keep the queue worker running until the export itself is **Completed**.

Queue Manager shows overall export progress for the active continuation. It can stay unchanged while selecting records or waiting on a slow source/storage operation. Row processing and file assembly update the percentage as work advances; the report page shows the last saved checkpoint. If every active continuation remains at 0% while the report page advances, update to a version containing the queue progress correction and recycle workers so they load the updated code.

If the export detail page shows a blank gap under **Progress**, the bar may be invisible because of an older styling issue. The corrected template uses the shared processing color and a light gray track. Updating the template restores the bar without restarting the export. While processing, the percentage beside Status and the bar both update from the same automatic status check; a manual reload is not needed.

**Quick checks:**

1. Inspect **Utilities → Queue Manager** and the [plugin logs](logging.md). A failed continuation may still have automatic retry attempts available; each step allows up to three attempts.
2. Confirm every worker can read and write the export's recorded local path or Craft volume. Changing Export settings does not redirect an existing export.
3. If workers run on different hosts, use shared persistent storage and the same Craft security key on all hosts. An ephemeral local directory cannot hold durable continuation data.
4. After retries are exhausted, repair the reported storage, source, or queue problem and generate a new export. Keep the failed record until you have collected its error and logs, then delete it through Report Manager.

**What to collect:** With the log level set to `info`, Report Manager logs each committed continuation's export ID, sequence, phase, elapsed seconds, peak process memory, and processed/written counts. Admission logs include successor queue job IDs. Restore the previous log level after diagnosis. Peak memory is the worker process's high-water mark, so a long-lived worker can include earlier jobs.

Selection and final assembly are budgeted separately from row generation. A repeatedly failing selection, exceptionally expensive individual record, slow storage, or final assembly can still exhaust its budget. Capture the failing phase and diagnostic error rather than increasing the global queue timeout without evidence. Custom sources and queued providers retain their existing single-job execution and need their own implementation review if they time out.

If a worker stops during a queued provider export or a custom source that runs in a single job, the next delivery checks whether another worker still owns the export. Once the worker has gone, Report Manager marks the interrupted export **Failed**. Generate a fresh export after checking the provider and worker logs. Completed files remain available through their original export records.

## Recovering temporary files

If a worker stops mid-export, first check **Utilities → Queue Manager**. Let a resumable job retry. A replacement worker can rebuild the file without the original temporary disk. An interrupted single-job export fails on redelivery so the provider won’t run twice. An interrupted immediate request has no queued retry.

Report Manager removes its own temporary files on exit. A hard stop can leave private data in `report-manager-work-<export UID>` under that worker’s Craft temporary directory. A retry or deletion can reclaim recognized attempts under the export lock when the worker can reach them. Automatic retention uses the same deletion path. With retention disabled, delete unwanted records manually after checking the job and collecting any errors.

- **Deletion failed.** Keep the export record. Check free space, directory ownership and permissions on the affected worker. The temporary root must resolve directly to a trusted directory and must not be world-writable. Private staging directories need mode `0700` and the output file needs `0600`. Restore the original worker’s access and retry deletion. Investigate unexpected files, links or a changed security key before removing anything.
- **The worker used a separate disk.** Ephemeral storage can disappear when the platform tears it down. A different host cannot clean a detached persistent disk, even if it successfully finishes or deletes the export. Have the operator drain workers using that disk, confirm the exact export UID and attempt against the incident records, and remove only verified abandoned staging on that host. If ownership is uncertain, isolate the disk for review. Never follow links, sweep the whole temporary directory or rely on age alone.

Leave provider input files, published downloads and encrypted `work-<export UID>` directories on export storage alone. Completed exports remove encrypted working data automatically. Failed exports retain it for deletion through Report Manager. Review the [worker setup](../feature-tour/exports.md#running-web-and-queue-workers-on-different-hosts) before restarting workers.

## A scheduled report fails with a foreign key error on `triggeredByUserId`

A signed-in user's request can start Craft's queue. Older versions could attach that user's ID to a scheduled export. If the account disappeared before the export was saved, the database rejected the new record. Several failed jobs can refer to the same scheduled run.

Update Report Manager and restart any long-running queue workers. Scheduled exports now leave the user ID empty. Manual exports still record who started them.

Check **Report Manager → Exports** for a completed export covering that run and **Reports** for the next run time. If the export completed and the schedule advanced, you can release the individual failed jobs for that run. If the report is still overdue, open the control panel and let the queue process the pending run before starting a manual export.

## Scheduled reports aren't generating

**Quick checks:**

1. Is **Settings → Scheduling → Enable Scheduled Reports** turned on? This master switch gates _all_ scheduled reports.
2. Does the individual report have its **Schedule** switch on, with a frequency selected?
3. Is the report **Enabled**?
4. Is a queue worker running? Scheduled runs are queued jobs too.

**Why it happens:** A report only runs automatically when the global switch _and_ the report's own switch are both on, the report is enabled, and the queue is processing. Check the report's **Next Run** time in the Reports list.

Report Manager owns one pending queue row per scheduled report. If a deployment or queue restore leaves duplicate pending rows for the same report, the scheduler collapses them automatically the next time it reconciles scheduled reports. Export cleanup uses a separate daily maintenance row and is also de-duplicated automatically.

Craft stores queue job descriptions when rows are queued, so date/time format changes apply to newly queued rows. Existing delayed rows keep their old label until they run or are requeued. Queue labels stay compact: numeric months render numerically, while short and long month settings both render as short month names.

## Old generated exports aren't being cleaned up

**Quick checks:**

1. Confirm **Settings → Export → Auto Cleanup Exports** is enabled.
2. Confirm **Export Retention (Days)** is greater than `0`; zero means keep everything.
3. Confirm a Craft queue worker is running and inspect failed queue jobs for the cleanup error.
4. Check the queued cleanup description against Craft's configured timezone. Automatic cleanup targets the next daily boundary.

**Why it happens:** Cleanup runs through a separate recurring queue family from per-report schedules. On delay-limited queue backends, the queue may show a succession of handoffs capped at 900 seconds before the final cleanup consumer is dispatched. Those intermediate jobs do not delete exports. A successful cleanup creates one successor; a failed cleanup stays observable and does not schedule another occurrence until normal bootstrap or a settings transition repairs the family.

A long-running cleanup can still own its lifecycle lock when another web or Control Panel request starts. Report Manager does not wait for that lock during ordinary bootstrap: it emits a debug diagnostic, leaves every cleanup queue row untouched, and lets the request continue. A later request retries reconciliation automatically, so the lock conflict alone does not mean cleanup failed or require manual queue changes. This diagnostic requires Craft’s `devMode` and debug logging.

Turning cleanup off, or setting retention to `0`, cancels cleanup consumers and handoffs without changing report schedules. Re-enable cleanup with a positive retention value to create one daily chain. Do not delete queue rows manually as routine maintenance; use the settings transition so only Report Manager's cleanup family is affected.

## An export cannot be deleted

If someone chose **Process Immediately** in Quick Export, a delete request can report a storage error while the file is still being generated. Refresh **Exports** after generation finishes and retry only the rows that remain. If the pending export was deleted before generation started, no file is created and you can run Quick Export again.

**Quick checks:**

1. Read the error returned by the single or bulk delete action. A storage-permission or availability error is retryable.
2. Confirm the export's recorded local path or recorded Craft volume still exists and is writable. The volume currently selected in settings may be different and is not used for this export.
3. For a volume export, verify the recorded volume UID, filesystem credentials, configured subpath, and provider availability.
4. Retry the same export after restoring access. Do not remove its database row manually.

**Why it happens:** Report Manager deletes only the exact location captured by the export record. It removes the database record only after the exact local file or volume object was deleted, or after that same authoritative location confirmed the file was already absent. Read-only storage, permission failures, unavailable providers, failed existence checks, failed local deletion, and other uncertain outcomes leave `storageType`, `storageVolumeUid`, and `filePath` unchanged so the operation can be retried safely.

Bulk deletion can complete some selected exports while preserving others. Its response reports the deleted and failed counts; every failed row remains listed and retryable. Retention uses the same rule and counts only complete file-and-record deletions.

## The Formie data source doesn't appear

**Quick checks:**

1. Is [Formie](https://verbb.io/craft-plugins/formie) installed _and_ enabled (not just required in Composer)?
2. Re-open **New Report** — the data source list is built from currently available sources.

**Why it happens:** The Formie source reports itself unavailable unless the Formie plugin is enabled. Craft Entries and Craft Categories are always available and need no extra plugin.

## "Download" is missing or a file says it's unavailable

**Quick checks:**

1. Is the export **Completed**? Pending/processing/failed exports have nothing to download.
2. Was the file cleaned up? Exports older than the **Export Retention (Days)** value are deleted by auto-cleanup.
3. Is the page showing **Missing file**, **Storage unavailable**, or **Unresolved storage**? They require different actions.

**Why it happens:** The download action only serves a completed file that exists in the storage captured when its export record was created. **Missing file** means that resolved location no longer contains the object. **Storage unavailable** means the recorded volume cannot currently resolve or operate. **Unresolved storage** means a legacy row has no proven ownership and is deliberately preserved without probing or guessing.

For an unavailable recorded volume, inspect that exact volume UID and its filesystem configuration. Missing components, invalid configuration, provider errors, read-only credentials, and operational failures stop the operation rather than falling back to `exportPath`, local storage, or the volume currently selected in settings. Report Manager resolves the recorded UID again later, so repairing that same volume restores access.

For unresolved storage, follow the evidence-driven upgrade process below. Do not move or delete the export, guess from current settings, or scan historical underlying-filesystem prefixes.

## Upgrading pre-release export storage records

This procedure is only for an existing pre-release installation whose exports table does not yet contain `storageType` and `storageVolumeUid`. Fresh installs create both nullable columns directly. Report Manager remains at schema version `1.0.0`; there is no migration file.

The upgrade is additive. It must preserve every report, export, setting, queue row, and object. Replace `YOUR_PREFIX_` everywhere with the installation's exact Craft table prefix, including the trailing underscore when one exists. With no prefix, the table is `reportmanager_exports`.

> [!CAUTION]
> Back up the exact exports table before altering it. Record the database engine, resolved table name, schema, indexes, row count, ordered ID list, and a deterministic SHA-256 fingerprint of all original columns. Keep the backup until owner review. Do not use `DROP`, `TRUNCATE`, `DELETE`, table recreation, plugin reinstall, or a database reset.

### Read-only preflight

MySQL/MariaDB:

```sql
SELECT VERSION() AS databaseVersion, DATABASE() AS databaseName;
SHOW COLUMNS FROM `YOUR_PREFIX_reportmanager_exports`;
SHOW INDEX FROM `YOUR_PREFIX_reportmanager_exports`;
SELECT COUNT(*) AS rowCount FROM `YOUR_PREFIX_reportmanager_exports`;
SELECT `id`, `filePath`
FROM `YOUR_PREFIX_reportmanager_exports`
ORDER BY `id`;
SELECT
    SUM(CASE WHEN `filePath` LIKE '/%' THEN 1 ELSE 0 END) AS unixAbsolute,
    SUM(CASE WHEN `filePath` NOT LIKE '/%' THEN 1 ELSE 0 END) AS otherPaths
FROM `YOUR_PREFIX_reportmanager_exports`;
```

PostgreSQL:

```sql
SELECT version() AS database_version, current_database() AS database_name;
SELECT column_name, data_type, character_maximum_length, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name = 'YOUR_PREFIX_reportmanager_exports'
ORDER BY ordinal_position;
SELECT indexname, indexdef
FROM pg_indexes
WHERE schemaname = current_schema()
  AND tablename = 'YOUR_PREFIX_reportmanager_exports'
ORDER BY indexname;
SELECT COUNT(*) AS "rowCount" FROM "YOUR_PREFIX_reportmanager_exports";
SELECT "id", "filePath"
FROM "YOUR_PREFIX_reportmanager_exports"
ORDER BY "id";
SELECT
    COUNT(*) FILTER (WHERE "filePath" LIKE '/%') AS "unixAbsolute",
    COUNT(*) FILTER (WHERE "filePath" NOT LIKE '/%') AS "otherPaths"
FROM "YOUR_PREFIX_reportmanager_exports";
```

Confirm that neither new column exists. Create a table-only database dump in a non-repository location, then record its SHA-256. For deterministic data preservation, export this original-column query in stable `id` order before and after the upgrade and compare the file hashes byte-for-byte:

```sql
SELECT `id`, `reportId`, `dataSource`, `entityId`, `entityName`, `combinedEntityIds`,
       `providerHandle`, `payload`, `metadata`, `warnings`, `dateRangeUsed`,
       `dateStartUsed`, `dateEndUsed`, `dateFieldUsed`, `fieldHandlesUsed`,
       `siteIdsUsed`, `format`, `filename`, `filePath`, `fileSize`, `recordCount`,
       `status`, `progress`, `errorMessage`, `triggeredBy`, `triggeredByUserId`,
       `startedAt`, `completedAt`, `dateCreated`, `dateUpdated`, `uid`
FROM `YOUR_PREFIX_reportmanager_exports`
ORDER BY `id`;
```

For PostgreSQL, use double quotes around the same identifiers and table name.

### Add the identity columns and classify proven local rows

MySQL/MariaDB:

```sql
ALTER TABLE `YOUR_PREFIX_reportmanager_exports`
    ADD COLUMN `storageType` varchar(16) NULL AFTER `filePath`,
    ADD COLUMN `storageVolumeUid` varchar(36) NULL AFTER `storageType`;

UPDATE `YOUR_PREFIX_reportmanager_exports`
SET `storageType` = 'local',
    `storageVolumeUid` = NULL
WHERE `storageType` IS NULL
  AND `filePath` LIKE '/%';
```

PostgreSQL:

```sql
ALTER TABLE "YOUR_PREFIX_reportmanager_exports"
    ADD COLUMN "storageType" varchar(16) NULL,
    ADD COLUMN "storageVolumeUid" varchar(36) NULL;

UPDATE "YOUR_PREFIX_reportmanager_exports"
SET "storageType" = 'local',
    "storageVolumeUid" = NULL
WHERE "storageType" IS NULL
  AND "filePath" LIKE '/%';
```

Only add a separate Windows drive-letter or UNC predicate when those paths actually exist and the exact predicate has been independently verified for the database engine. Do not add speculative path rules.

> [!WARNING]
> Never bulk-assign relative rows to the current volume. A current setting does not prove historical ownership. Do not use the underlying filesystem, scan arbitrary volumes or old prefixes, or move, copy, rewrite, or delete objects.

A relative row can be assigned only when the exact volume UID is known, that volume resolves, Craft's Volume wrapper proves the exact recorded `filePath` exists, and the relationship is unambiguous. Review an evidence table containing row ID, path, candidate UID, wrapper existence result, and the reason before executing an exact-ID update:

```sql
UPDATE `YOUR_PREFIX_reportmanager_exports`
SET `storageType` = 'volume',
    `storageVolumeUid` = 'VERIFIED-VOLUME-UID'
WHERE `storageType` IS NULL
  AND `id` IN (REVIEWED_ID_1, REVIEWED_ID_2);
```

PostgreSQL:

```sql
UPDATE "YOUR_PREFIX_reportmanager_exports"
SET "storageType" = 'volume',
    "storageVolumeUid" = 'VERIFIED-VOLUME-UID'
WHERE "storageType" IS NULL
  AND "id" IN (REVIEWED_ID_1, REVIEWED_ID_2);
```

Rows that cannot meet every condition must keep both columns `NULL`.

### Post-upgrade verification

MySQL/MariaDB:

```sql
SHOW COLUMNS FROM `YOUR_PREFIX_reportmanager_exports`
WHERE Field IN ('storageType', 'storageVolumeUid');
SELECT COUNT(*) AS rowCount FROM `YOUR_PREFIX_reportmanager_exports`;
SELECT `storageType`, COUNT(*) AS rowCount
FROM `YOUR_PREFIX_reportmanager_exports`
GROUP BY `storageType`
ORDER BY `storageType`;
SELECT `id`, `filePath`, `storageType`, `storageVolumeUid`
FROM `YOUR_PREFIX_reportmanager_exports`
WHERE `storageType` IS NULL
ORDER BY `id`;
SELECT `id`, `filePath`, `storageType`, `storageVolumeUid`
FROM `YOUR_PREFIX_reportmanager_exports`
ORDER BY `id`;
```

PostgreSQL:

```sql
SELECT column_name, data_type, character_maximum_length, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name = 'YOUR_PREFIX_reportmanager_exports'
  AND column_name IN ('storageType', 'storageVolumeUid')
ORDER BY ordinal_position;
SELECT COUNT(*) AS "rowCount" FROM "YOUR_PREFIX_reportmanager_exports";
SELECT "storageType", COUNT(*) AS "rowCount"
FROM "YOUR_PREFIX_reportmanager_exports"
GROUP BY "storageType"
ORDER BY "storageType";
SELECT "id", "filePath", "storageType", "storageVolumeUid"
FROM "YOUR_PREFIX_reportmanager_exports"
WHERE "storageType" IS NULL
ORDER BY "id";
SELECT "id", "filePath", "storageType", "storageVolumeUid"
FROM "YOUR_PREFIX_reportmanager_exports"
ORDER BY "id";
```

Verify the original row count and ID list are unchanged, every proven absolute row is `local`, ambiguous relative rows remain unresolved, and the ordered original-column export has the same SHA-256 as the preflight file. Recheck exact known objects through Craft's Volume wrapper. Keep the backup until the result is reviewed.

If application code must be rolled back, leave the two nullable columns and their identity data in place. There is intentionally no `DROP COLUMN` rollback.

## Saving the export path fails with a validation error

**Quick checks:**

1. Use a Craft path alias — only `@storage` and `@root` are allowed (e.g. `@storage/report-manager/exports`).
2. Make sure the resolved path is **outside** the webroot.
3. Avoid `..` segments and the project root itself.

**Why it happens:** Export paths are validated for security. A path that resolves into the webroot, to the project root, or contains `..` is rejected. To store exports elsewhere, select an asset volume instead.

## Craft Cloud warns about local export storage

Craft Cloud's application filesystem is ephemeral, so exports written to a custom/local path may disappear during deployments, restarts, or environment replacement. A selected Craft volume is also unsafe for persistent Cloud exports when its underlying filesystem is local. Choose a volume using Craft Cloud's **Cloud** filesystem type and review Craft's [local filesystem migration guidance](https://craftcms.com/docs/cloud/assets.html#local).

The warning follows the effective `exportPath` and `exportVolumeUid` after `config/report-manager.php` overrides. Check the config file when CP fields are disabled or differ from their stored values. Successfully resolving a valid non-local filesystem suppresses this warning only and does not certify third-party Craft Cloud compatibility.

The local-storage warning is informational and does not modify settings or runtime export behavior. An unavailable configured volume is reported separately, is not classified as durable or as a local fallback, and fails closed until the same UID resolves again. Check Report Manager's logs and the failed export record for the actionable error. The settings page classifies the configured components without probing provider credentials or performing storage I/O.

## A user can't see the reports or can't download

**Quick checks:**

1. Granting a parent permission does **not** grant its children — Craft's nested permissions are gated independently.
2. For read access to reports, grant `reportManager:manageReports`. To download files, grant `reportManager:downloadExports`. To run a report, grant `reportManager:createExports`.

**Why it happens:** Each operation has its own permission. See [Permissions](../developers/permissions.md) for the full tree and example role setups.

## CSV opens with strange characters in Excel

**Quick checks:**

1. Is **Include BOM** enabled in **Settings → Export → CSV Settings**?

**Why it happens:** Without a UTF-8 BOM, some versions of Excel misread non-ASCII characters. The BOM is on by default; keep it enabled for Excel compatibility, or export to **Excel (XLSX)** directly.
