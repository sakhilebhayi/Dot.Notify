# Enterprise readiness audit: final report (Dot.Notify)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **5.1 / 10** |
| Independent re-score (EA-8, `42dea01`) | **7.2 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical and no code-level High were found on the security side. The reviewers found the delivery core sound: signed ingest with a replay guard,
inbound webhooks that refuse an unknown token and a bad signature with the same answer, an outbound address check that pins the connection and does
not follow redirects, every Livewire action authorised against the row's own company, an atomic claim so three workers never send one message twice,
and idempotency that held under eight-way races. Performance was the strongest area (8.2): dashboard, search and log pages stayed under 40 ms from
1,000 to 100,000 log rows, and 600 concurrent ingests through three workers produced no lock error and no duplicate.

**Why the target is not reached.**

1. **Functional correctness (6.0) and email (6.3) were the weakest areas.** Two Highs were in the delivery path and are fixed here: schedules in another
   time zone fired hours late, and a rule's saved "conditions" were never evaluated. A third, a global and permanent suppression after any 5xx mail
   reply, is also fixed. Batches and schedules still have no screen to create them, and a failed message cannot be retried from the log.
2. **Backups and monitoring (O-01, O-03).** The only database snapshot is the one taken at deploy, on the same disk. There is no scheduled backup, no
   off-host copy, no rehearsed restore, and nothing watches `/up`, the cron heartbeat or backup age. These need owner decisions (and the cron order is
   deliberately "essential only").
3. **Retention is paused (P-01).** `notify:prune` does not run under the essential-only cron order, so delivery logs grow without a bound until the
   owner decides to add it.
4. **Membership changes reach Notify only at sign-in (S-04)**, the entitlement check fails open on an unreachable answer, and the content security
   policy still allows inline and eval scripts (S-03).
5. **Recipients without an account have no access or erasure route (S-05),** and there is no bounce or complaint handling after the mail server has
   accepted a message (E-02).

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #35 | Baseline 5.1, findings register, plan |
| EA-1 security and tenant isolation | #36 | Ingest and webhook hardening, outbound address guard |
| EA-2 reliability and communication | #37 | Atomic claim, retries, schedules catch-up, scheduler heartbeat, essential cron |
| EA-3 POPIA and email | #39 | Suppression, one-click unsubscribe, branded mail, retention, data export |
| EA-4 functional and AI | #41 | AI draft bounded and honest, functional gaps |
| EA-5 UX and accessibility | #49 | Switches, focus, headings, contrast, axe in CI |
| EA-6 performance | #51 | Indexes, range filters, bounded search counts, measured at 400k rows |
| EA-7 CI, operations, code quality | #52 | PHPStan zero and gated, Pint and audit in CI, tested-commit deploy, consistent snapshot, honest health checks, safe config |
| EA-8 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `42dea01`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.8** | Security and operations | No Critical or High; signing, replay, SSRF and per-row authorisation held; deducted for a team scope that did nothing when a person had no current company, an unlimited AI draft, a permissive CSP, sign-in-only role refresh, no recipient access or erasure |
| Functional correctness | 15% | **6.0** | Functional | Idempotency, atomic claim, backoff, unsubscribe and escaping held; schedules fired at the wrong hour, rule conditions were not evaluated, a sent message could be sent twice if its record failed to save, batches and schedules have no creation path |
| UX/UI quality | 15% | **7.2** | UX and code | Clear hierarchy, honest status wording, a working first run; no retry for a failed message, the log shows the newest 20 only, Team and Profile are stock Jetstream |
| Accessibility | 10% | **7.6** | UX and code | No sideways scroll from 320 px, skip link and focus rings work; label-in-name on three buttons, contrast failures on the team page, heading order on Jetstream pages |
| Email and notifications | 10% | **6.3** | Functional | One-click unsubscribe, escaping and per-platform sender are right; any 5xx reply silenced the address everywhere, no bounce handling, no alert for failed deliveries, no delivery id on outgoing webhooks |
| Performance and scalability | 10% | **8.2** | Functional | Flat from 1k to 100k rows, no N+1, 600 concurrent ingests clean; retention paused, metrics and export scan a company's rows, 34 to 40 queries on the dashboard |
| Code quality and architecture | 10% | **7.4** | UX and code | Pint and PHPStan zero, 1000 tests; README contradicted the code, dashboard logic in route closures, two Tailwind versions in `package.json` |
| Infrastructure and operations | 10% | **7.4** | Security and operations | Tested-commit deploy, snapshot, locked crontab, post-deploy probes; no scheduled or off-host backup, no monitoring, no `permissions:` block |
| **Weighted total** | 100% | **7.2** | | 5.1 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| F-01 | High | A schedule's next run was stored in its own wall-clock time and read as UTC, so 09:00 in South Africa fired at 11:00 | **Fixed**: stored in UTC; a migration clears old values so they are recomputed. Test added |
| F-02 | High | A rule's conditions were saved but never evaluated | **Fixed**: ingest and the inbound webhook evaluate equality, one-of and `_gt/_gte/_lt/_lte/_not`; unmet means nothing is sent and the event says why. Tests added |
| E-01, S-10 | High | Any 5xx mail reply (full mailbox, spam rejection) suppressed the address for every company and notice, with no way back | **Fixed**: only a mailbox that does not exist is suppressed; a command `notify:clear-suppression` clears one. Tests added |
| F-03 | Medium | If recording a send failed, the job retried and the message went out twice | **Fixed**: a failure to save is retried once and then left as "sending" for the sweeper to report as unknown. Test added |
| F-06 | Medium | A channel switched off after queueing still sent | **Fixed** for queued delivery. Test added. Webhook and schedule paths now pass through the same dispatcher |
| S-01 | Medium | The team scope did nothing for a signed-in person with no current company | **Fixed**: they see nothing. Test added |
| S-02 | Medium | The AI draft had no limit and an unvalidated channel type | **Fixed**: ten drafts an hour per person, known channel types only. Test added |
| F-08 | Low | In-app delivery matched the address case-sensitively | **Fixed** |
| A-01 | High | Label-in-name failures on "Send test" and "Change address" | **Fixed** for the two channel buttons; the account button is in the shared Dot UI bundle |
| A-02 | Medium | Contrast on the team member role links and Leave/Remove | **Fixed** |
| C-01 | High | README said there was no rule screen, no webhook receiver and no schedule model | **Fixed** |
| O-02 | Medium | CI had no `permissions:` block | **Fixed** (read-only). Action pinning by commit and a secret scan are open |
| O-04 | Low | Deploy did not warn on `MAIL_MAILER=log` | **Fixed**: a warning in the deploy log |
| U-01 | High | No retry for a failed message | Open: a failed message clears its body on purpose (privacy), so retry needs a design decision about how long to keep it |
| F-04, F-05 | Medium | Batches and schedules have no create or run screen | **Owner/design**: build them or remove the dashboard section |
| F-07 | Medium | Rate-ceiling drops are permanent and look like a 202 | **Owner**: whether to defer instead |
| E-02, E-03, E-04 | Medium | No bounce or complaint handling, no failed-delivery alert, no delivery id on outgoing webhooks | Open |
| O-01 | High | No scheduled database backup, no off-host copy, no rehearsed restore | **Owner**: backup target, where `APP_KEY` is kept, and the cron scope |
| O-03 | Medium | Nothing watches `/up`, the heartbeat, failed jobs or backup age | **Owner**: an uptime monitor and an alert channel |
| P-01 | Medium | `notify:prune` is paused by the essential-only cron order | **Owner**: add it to the essential list or accept growth |
| S-03 | Medium | CSP allows inline and eval scripts | Open |
| S-04 | Medium | Roles and removal refresh at sign-in only; entitlement fails open | **Owner**: whether failing open is acceptable |
| S-05 | Medium | No access or erasure path for recipients without an account | **Owner**: retention periods, an information-officer contact, a request process |
| U-02 to U-09, A-03 to A-07, C-02 to C-07 | Med/Low | Log capped at 20 rows, stock Jetstream pages, no webhook screen, mobile selected-message position, heading order, Tailwind v3/v4, route-closure logic, skipped stock tests | Open: design work through the design skills |
| F-09 to F-11, E-05 to E-08, P-02 to P-05, S-06 to S-09, S-11, O-05, O-06 | Low | The remaining Low items in the reviewers' reports | Open |

## 5. Regression check

The schedule fix changes only the stored value of `next_run_at`, and the migration clears rows saved the old way for schedules in a non-UTC time
zone; they are recomputed on the next run. Rule conditions can only hold a message back, never send one that was not sent before, and a rule with no
conditions behaves exactly as before. The suppression change is narrower than before: fewer addresses are silenced, and every previously
suppressed row stays until cleared. The channel check makes a message fail with a stated reason instead of sending. The team scope now returns
nothing for a person without a current company, where it returned everything. The full suite (1013 tests), PHPStan (zero, no baseline) and Pint
pass. Not re-measured: the schedule fix against a real clock in South Africa, and the AI limit against the live provider.

## 6. What the owner needs to do

1. Decide the backup plan: a scheduled backup, an off-host copy, where `APP_KEY` is kept apart from backups, and a rehearsed restore.
2. Decide the cron scope so `notify:prune` (retention) runs, and set an uptime monitor on `/up` with an alert for `/up/scheduler`, failed jobs and backup age.
3. Decide how a failed message may be retried (and how long its body may be kept), whether rate-limited events are deferred, and whether to build or remove batches and schedules.
4. Decide the POPIA wording and process for recipients without an account (access, erasure, an information-officer contact).
5. Confirm `MAIL_MAILER` on the host is a real mailer, and check SPF, DKIM and DMARC for the sending domain.
6. Decide whether failing open on an unreachable entitlement answer is acceptable, and how fast a removed member should lose access.
