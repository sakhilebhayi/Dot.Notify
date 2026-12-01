# EA-6 performance measurements (Dot.Notify)

Measured 2026-12-01 on a local copy of the app (PHP 8.5, SQLite in WAL mode with IMMEDIATE transactions, `php artisan serve`,
one process) with **50,000 delivery-log rows and 20,000 inbound events** in one company: about 500 times production's size
today. The machine was shared with other test runs, so treat single numbers as ±30 %; the before/after direction is what
counts. Method: `bench.sh` (15 requests per page, 100 signed ingest calls), plus an in-process run of 300 events through
`EventIngestor` to remove HTTP and PHP-start-up noise. Nothing was run against production.

| Measure | Before EA-6 | After EA-6 | Change |
| --- | ---: | ---: | --- |
| Dashboard, median (p90) | 476 ms (719) | 312 ms (418) | range filters instead of `whereDate()`, covering index for per-channel counts |
| Search page, median (p90) | 1,072 ms (1,409) | 435 ms (612) | counts stop at 1,000 ("1,000+"), newest-first index |
| Ingest over HTTP, median | 91 ms | 111 / 276 ms (two runs) | noise: PHP start-up dominates; see the in-process row |
| Ingest in-process, median | 3.5–4.7 ms | 4.0–4.7 ms | the new indexes cost ingest nothing measurable |
| Sweeper (`notify:dispatch-queued`) | 1.36 s | 0.67 s | `created_at` and stranded-event indexes |
| Retention prune (dry run) | 1.00 s | 0.75 s | `created_at` indexes |

## Capacity, from these numbers

- **Ingest** holds the SQLite write lock for about 4 ms per event, so one database accepts on the order of 200 events a
  second. That is far above today's traffic (a handful an hour) and above what the shared host's PHP workers would serve.
- **Delivery** is limited by the queue worker, not the database. The host runs `queue:work --max-time=50` from cron every
  2 minutes (the shared-account load spread), so a worker is busy about 40 % of the time. At roughly 0.5–1 s per SMTP send
  that is about 25–50 emails a minute. A burst larger than that waits in the queue (it is not lost) and drains over the
  next minutes. Running the worker every minute would roughly double it; that is an owner decision because of the host's
  CPU limits (the 2026-11-27 incident).
- No load test was run against production, and none should be: the host is shared by every Dot app.
