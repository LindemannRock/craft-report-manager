# Scheduling

Reports can generate automatically on a recurring schedule, so a fresh export is always waiting without anyone clicking **Generate Now**.

## Two Levels of Control

![The Schedule switch and Frequency in a report's sidebar](../images/scheduling-sidebar.webp)

Scheduling is gated by a global switch *and* a per-report switch — both must be on for a report to run automatically:

1. **Global** — **Settings → Scheduling → Enable Scheduled Reports**. The master switch. When off, no report runs on a schedule, regardless of its own setting. (Manual generation and export cleanup are unaffected.)
2. **Per report** — the **Schedule** switch and **Frequency** in the report's sidebar. Only shown when the global switch is on.

The **Default Schedule** setting determines the frequency pre-selected for new reports.

## Frequencies

| Value | Runs |
|-------|------|
| `disabled` | Not scheduled |
| `every6hours` | Every 6 hours |
| `every12hours` | Every 12 hours |
| `daily` | Once a day |
| `daily2am` | Daily at 2:00 AM |
| `weekly` | Once a week |
| `monthly` | Once a month |
| `every2months` | Every 2 months |
| `quarterly` | Every 3 months |
| `every6months` | Every 6 months |
| `yearly` | Once a year |

## How It Runs

Report Manager queues one job per enabled, scheduled report. When a report's job fires it generates the export(s), records the run, recalculates the report's **next scheduled** time, and re-queues itself for that next run. You can see a report's **Last Run** and **Next Run** in the Reports list and in the report sidebar.

Calendar frequencies keep their cadence from the previous **Next Run**, even when the queue worker starts late. If the worker is late by more than one calendar occurrence, Report Manager generates the current export batch once and advances **Next Run** to the first future occurrence; it does not create a backlog of catch-up exports. Saving, editing, or re-enabling a schedule still establishes a fresh anchor from that change.

Before queueing the first export, Report Manager saves the due time, selected entities, format, filters, and separate or combined mode for that run. If a worker stops halfway through, its replacement continues with the remaining exports. Deleting an export from history does not cause the scheduler to recreate it. Editing a report changes future runs. An active run finishes its original selection and keeps the next run time set by your edit.

On Craft’s database queue, each child export, its queue row, and the saved progress commit together. A queue proxy sends a separate notification. If the proxy reports a push error after a worker has started or completed the export, the scheduler counts the export as queued and preserves its status and file. A rejected export that no worker claimed is counted as failed. If the producer stops after sending it, recovery can deliver another job for the same export record.

> [!TIP]
> Scheduled jobs run on Craft's queue. A queue worker must be running for scheduled reports to fire on time. The exports they produce follow the same queue, status, and retention flow as manual exports — see [Exports](exports.md).

Craft stores queue job descriptions when rows are queued, so date/time format changes apply to newly queued rows. Existing delayed rows keep their old label until they run or are requeued. Queue labels stay compact: numeric months render numerically, while short and long month settings both render as short month names.

Turning the global switch off removes the queued scheduled-report jobs; turning it back on re-queues them.
