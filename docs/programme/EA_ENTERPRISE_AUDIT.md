# Enterprise readiness audit — Phase 1 baseline and remediation plan (Dot.Notify)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run unchanged with "InfoDot" read as "Dot.Notify":
13 phases, the same severity scale, the same scorecard weights, target 9.5–10 earned only by evidence.
Audited: `main` at `72dfc0f` (the repository's default branch, confirmed through the GitHub API; the owner's local checkout is on
`feat/reverb-realtime-core` and was not used). Production runs the same commit: the last deploy (run 46040725407, 2026-11-27)
completed and only its smoke check went red (see O-11).
Method: four read-only audits in parallel (security and tenancy; delivery, email and POPIA; operations, CI, performance and code
quality; functional, UX and accessibility), the local test suite, PHPStan, Pint and dependency audits, direct checks of the live site,
TLS and mail DNS, and a spot-check of every High finding against the code. Nothing was changed in production and no real data was
touched. Exact exploit paths for the two High security findings are kept outside this public repository until EA-1 ships.

**Why this platform weighs more than its size.** Dot.Notify is the shared delivery service: Dot.Sheet and Dot.Projects already send
mention and approval mail through it (their `integrations:deliver` outbox → `POST /api/ingest/events`), and every platform in
`config/ecosystem.php` can be given a secret to call it. A fault here is a fault in every platform's notifications. The audit
therefore gave extra weight to caller authentication, delivery reliability, deliverability, template injection, recipients' data
under POPIA and the blast radius of an outage.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 95 PHP files in `app/` (7,242 lines), 7 Livewire components, 13 models, 7 policies, 22 migrations, 108 views, 59 routes, 77 test files | file counts, `route:list` |
| Tests | **917 tests: 909 pass, 8 skipped** (disabled Jetstream features), 5,281 assertions, ~80 s, PHP 8.5 + SQLite. CI runs them on PHP 8.4 | `phpunit` |
| Static analysis | PHPStan **cannot run**: `phpstan.neon.dist` excludes a file that does not exist. With that line removed, level 5 reports **57 errors**. Not in CI | `phpstan analyse` |
| Style | `pint --test` passes; not in CI | `pint` |
| Dependencies | `composer audit`: **15 advisories in 8 packages** (symfony/mime medium — header injection; http-foundation ×5, http-kernel ×2, mailer ×2, routing ×3, yaml; laravel/framework low). `npm audit --omit=dev`: 0. `composer.lock` is out of date with `composer.json` | audits |
| Live site | `/` 200, `/up` 200, `/login` → 302 `/sso/login`, `/register` → `/sso/login?screen=register`, `/api/user` 401, unsigned ingest 401 with a generic body | `curl`, 2026-12-01 |
| Live headers | **No HSTS, no CSP, no `X-Frame-Options`, no `nosniff`, no Referrer-Policy.** Session cookie secure, httponly, lax. (InfoDot sends the full set; Notify sends none) | `curl -I` |
| Live TLS | TLS 1.2 and 1.3 only; Let's Encrypt certificate valid to 2027-01-16 | `openssl` |
| Live exposure | `.env`, `.git`, logs, the app folder's `.env`, `artisan`, `database.sqlite` → 403/404 from outside | `curl` (status and first bytes only) |
| Mail DNS (`infodot.co.za`) | SPF present, `~all`. DKIM `default` present. **DMARC `p=none`, no reporting address** | `dig` |
| Deploys | Manual (`workflow_dispatch`, main only, CI gate). **Last three runs red** at the smoke check (false positive, O-11); 2026-11-19 was the last green | `gh run list` |
| Cron | Owner's essential-only order adopted: `notify:dispatch-queued` and `notify:dispatch-schedules` are in the essential list and survive the filter; `queue:work` runs from its own crontab line (every 2 min, `--max-time=50`). `PublishMetrics` (Analytics snapshot) is paused, which does not affect delivery | `config/dot_cron.php`, `EssentialCron`, `deploy.yml` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **4.5** | No Critical. Strong core: timing-safe HMAC on ingest, idempotency key, 64 KB cap, per-platform+company rate limit, secrets encrypted at rest, team-scoped models and policies everywhere in the UI, SSRF guard with pinned DNS and no redirects, templates filled by a one-pass replace (no code execution). Lost on two Highs: an ingest credential is not bound to the companies it may send into (S-01) and email recipients are not limited to company members (S-02); no security headers live (S-07); 15 dependency advisories (S-08); no retention at all (D-01); marketing mail with no unsubscribe (E-01); an inaccurate privacy policy (D-03). |
| Functional correctness and regression stability | 15% | **5.0** | 917 green tests with good coverage of claiming, backoff, idempotency and team scope. Lost on: a notification can be lost for good when routing fails after the event row is written (R-01); Dot.Sheet and Dot.Projects events have no catalogue entry or default rule, so unless a company built a rule by hand they end as `no_rule` and **nothing is sent** (R-02); Webhook and Slack channels cannot be given a URL (F-01); SMS and Push are offered but always fail (F-02); password-gated profile actions are unusable for SSO accounts (F-03). |
| UX/UI quality and usability | 15% | **5.5** (static only) | The message-pad dashboard is honest and state-driven, with empty, loading and confirm states. Lost on a landing page that promises SMS, push, schedules, webhooks and delivery tracking the product does not provide (U-01), AI-only templates (F-04), no screens for schedules, inbound webhooks or preferences (F-07), an internal wiki reference in help text (U-02) and stock Jetstream pages inside the shell (U-06). Not yet verified in a browser. |
| Accessibility | 10% | **6.5** (static only) | Skip link, one h1 on app pages, `:focus-visible`, focus-trapped drawer, proper switch, reduced motion, 44 px touch targets. Lost on the bell panel (A-02), missing h1 on Jetstream pages (A-01), and no axe or keyboard pass in CI or by hand (T-01). |
| Email and notification reliability | 10% | **4.0** | The pipeline is well built: atomic row claim plus unique jobs (no double send), classified failures with 30 s → 32 min backoff, stuck `sending` rows failed rather than resent, caller sees 202/200 asynchronously. Lost on R-01 and R-02 above, SMTP 5xx retried as transient and no bounce handling (R-04), plain-text `Mail::raw` with no unsubscribe or `List-Unsubscribe` (E-01), caller-chosen `security` type bypassing opt-outs (E-02), a 24 h scheduler mutex that can stall delivery for a day (R-03), DMARC `p=none` (E-05), and **no live send verified**. |
| Performance and scalability | 10% | **5.0** | Ingest is cheap and asynchronous, no polling, indexes on the hot log columns. Lost on unbounded growth of logs, inbound events and failed jobs (P-01), per-render aggregates (P-02), a schedule loop that scans every schedule every minute (P-03), a missing rule index (P-05). **No response time or throughput has been measured.** |
| Code quality and architecture | 10% | **6.0** | Clear services (`EventIngestor`, `NotifyDispatcher`, `Redactor`, `UrlGuard`/`SafeHttp`), catalogue-driven events, drift tests on vendored packages. Lost on a broken PHPStan config with 57 errors (O-01), an untested raw-curl AI service with no timeout (Q-01), schedule logs that skip rules, events and types (Q-02), an unlocked rate ceiling (Q-03). |
| Infrastructure and operational reliability | 10% | **4.5** | Gated, main-only deploy with a rollback copy, production invariants and a careful shared-crontab writer. Lost on: no database backup before migrations unless SQLite (O-02); no security headers (S-07); deploy smoke check red on a false positive for three releases, so a real failure would not stand out (O-11); `/up` proves only boot, `/up/realtime` is permanently 503 (O-04, O-05); no scheduler heartbeat or failed-job alert; logs never rotate (O-07); `.env.example` unsafe defaults (O-06); no `SECURITY.md`, `security.txt` or Dependabot (O-10). |
| **Weighted total** | 100% | **5.1 / 10** | |

No Critical issue was found. Twelve Highs block the gate (the brief: a high score never compensates for an unresolved serious
isolation failure or broken core workflow): S-01, S-02, D-01, R-01, R-02, E-01 (security, data and delivery), F-01, F-02, F-03,
U-01 (functional and product honesty) and O-01, O-02 (operations).

## 3. Blast radius

| Failure | Effect on other platforms | Today |
| --- | --- | --- |
| Notify down or 5xx | Callers get 5xx; their outboxes keep the event and retry. Mail is delayed, not lost, as long as the caller's outbox retries long enough | Correct design. No alert reaches a person (O-05) |
| A deploy fails after maintenance mode | Site left down on purpose; every platform's notifications queue up until a person acts | By design; acceptable only with an alert and a runbook (O-03) |
| Cron or queue worker stops | Ingest still answers 202, so callers think all is well; nothing is delivered | No heartbeat or backlog check (O-05). The 24 h mutex (R-03) is one way this happens |
| Routing throws after the event row is written | The event is lost; the caller's retry is answered as a replay (R-01) | **High** |
| One platform's ingest secret leaks | Messages into any company, to any address, through the shared mailer (S-01, S-02) | **High** |
| Mail reputation of `infodot.co.za` damaged | Every platform's mail, and InfoDot's own, goes to spam | DMARC `p=none`, no bounce handling (R-04, E-05) |
| Notify data store | Holds recipient addresses and message previews for every company, forever (D-01) | **High** (POPIA s14) |

## 4. Findings register

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **High** | A platform's ingest credential is not bound to the companies that use that platform or hold Dot.Notify; ingest sits outside the entitlement check | `IngestEventController`, `routes/web.php`; detail held privately |
| S-02 | **High** | Email recipients are not limited to members of the company (in-app delivery is); the shared mailer can be made to write to any address | `IngestEventController`, `NotifyDispatcher::deliverEmail`; detail held privately |
| S-03 | Medium | The caller can override the rule's channel with any active channel of the company | `EventIngestor.php:60,99-112` |
| S-04 | Medium | Uncatalogued events skip data filtering and the rule match ignores the sending platform | `EventIngestor.php:43-53,128-133` |
| S-05 | Medium | Inbound webhooks: signature over the body only, no timestamp or replay store | `WebhookInboundController.php:43-49` |
| S-06 | Medium | Inbound webhooks take the recipient from the payload and store the payload unredacted | `WebhookInboundController.php:63-66,121-130` |
| S-07 | Medium | No security headers or CSP (none in the app, none live) | `bootstrap/app.php`, live `curl -I` |
| S-08 | Medium | 15 composer advisories; stale lock file; no audit gate in CI | `composer audit` |
| S-09 | Medium | Entitlement check fails open when InfoDot does not answer (documented choice; to be confirmed with the owner) | `EnsureCompanyEntitled.php` |
| S-10 | Low | SSRF guard misses some IPv6 transition ranges; only the first resolved address is pinned | `UrlGuard.php:20-25`, `SafeHttp.php:38-39` |
| S-11 | Low | Ingest signature does not cover method or path; no two-key overlap for secret rotation | `IngestSignature.php:27-35` |
| S-12 | Low | Ecosystem token login accepts non-expiring tokens; Sanctum tokens never expire | `EcosystemAuthController.php:54-79`, `config/sanctum.php:53` |
| S-13 | Low | Local password login stays reachable wherever `DOTSSO_ENABLED` is false (on live); `.env.example` ships it off | `.env.example:131-139` |
| S-14 | Low | `.env.example`: debug on, env local, debug logs, session unencrypted, no trusted proxies | `.env.example:2,4,18,29` |
| S-15 | Low | Slack text is sent as mrkdwn: payload values can inject links | `NotifyDispatcher.php:171` |
| S-16 | Low | Inbound-webhook logs carry no event or type, so per-event opt-outs never apply | `WebhookInboundController.php:123-132` |
| D-01 | **High** | No retention: delivery logs (recipient, plaintext preview), inbound payloads, notifications and failed jobs are kept forever (POPIA s14) | no `Prunable`, no prune schedule |
| D-02 | Medium | Uncatalogued payloads are stored whole; `body_preview` is plaintext | `Redactor.php:16,28`, `EventIngestor.php:70` |
| D-03 | Medium | Privacy policy: legal name misspelt, describes SMS/push data never collected, no retention period, no cross-border disclosure for AI drafting (s72) or subprocessor list; cookie policy undercounts cookies | `resources/markdown/policy.md:3,28,41,62`, `cookies.md:7` |
| D-04 | Low | Account deletion leaves the user's `notifications` rows; no data export | `DeleteUser.php` |

### Delivery reliability and email
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| R-01 | **High** | The inbound event row is written outside the routing transaction; if routing throws, the event stays `received`, the caller gets 500, and its retry is answered as a replay — the notification is lost. Nothing sweeps `received` events | `EventIngestor.php:55-81`, `DispatchQueuedNotifications.php:40-49` |
| R-02 | **High** | Dot.Sheet (`sheet.*`) and Dot.Projects (`project.*`) events are not in the catalogue, so no default rule is created: without a hand-made rule they end `no_rule` and nothing is sent; their data is stored unfiltered | `config/notify_events.php` (tasks, hr, auction, ehail only), `EventIngestor.php:135-138` |
| R-03 | Medium | `withoutOverlapping()` keeps the default 24 h mutex: a killed run blocks the sweeper and schedules for up to a day | `routes/console.php:20-29` |
| R-04 | Medium | Every mail exception, SMTP 5xx included, is retried as transient; no bounce or complaint handling, no suppression list | `NotifyDispatcher.php:75-77,176-187` |
| R-05 | Medium | Schedule runs have no transaction; a crash mid-loop loses the rest of that minute; schedule logs store unrendered templates | `DispatchDueSchedules.php:43-60` |
| R-06 | Medium | Webhook and schedule logs wait for the sweeper (up to a minute, or a day under R-03) | `WebhookInboundController.php:123-131` |
| R-07 | Low | Job `$tries=5` overrides the worker's `--tries=3`; `.env.production.example` says Redis, which the host lacks | `DeliverNotifyLog.php:30-32` |
| R-08 | Low | With `BROADCAST_CONNECTION=reverb` and no Reverb, every in-app broadcast lands in `failed_jobs` | `.env.example:33` |
| E-01 | **High** | Callers may send `marketing` mail; mail has no unsubscribe link or `List-Unsubscribe` header, and recipients without a Notify account cannot opt out (POPIA s69) | `IngestEventController.php:71`, `NotifyDispatcher.php:184-186`, `NotifyPreference.php:65` |
| E-02 | Medium | For uncatalogued events the caller sets the type, so `security` bypasses every opt-out | `EventIngestor.php:177`, `NotifyDispatcher.php:102` |
| E-03 | Low | `MAIL_FROM_ADDRESS` falls back to `hello@example.com`; docs disagree; every platform's mail says "Dot.Notify" with no origin line or Reply-To | `config/mail.php:114` |
| E-04 | Low | `MAIL_MAILER` defaults to `log`; invite and claim-code mail send inside the web request | `config/mail.php:17` |
| E-05 | Medium | DMARC `p=none` with no reporting address; SPF `~all` (owner: DNS) | `dig` |
| E-06 | Medium | No live end-to-end send has been verified (ingest → queue → SMTP → inbox) | — |

### Functional and UX
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** | Adding a channel asks only type and name: Webhook and Slack channels can never get a URL, so every send through them fails | `channel-manager.blade.php:12-33` |
| F-02 | **High** | SMS and Push are offered as channel types but always fail ("no configured provider") | `channel-manager.blade.php:17-18`, `NotifyDispatcher.php:139-140` |
| F-03 | **High** | SSO accounts get a random password, yet change password, 2FA, log out other sessions and delete account all ask for it | `ProvisionUserFromInfoDot.php:84`, `profile/*` |
| F-04 | Medium | Templates can only be AI-generated; no manual create, edit, toggle or delete | `template-editor.blade.php` |
| F-05 | Medium | An AI failure shows nothing; the no-key fallback signs every company's template "The InfoDot Team" | `AiNotifyService.php:22-40` |
| F-06 | Medium | No way to test a channel, yet health and the dashboard depend on its test status | `NotifyChannel.php:45-48` |
| F-07 | Medium | No screens for schedules, inbound webhooks, batches or recipient preferences; the batches empty state invites an action that does not exist | `dashboard.blade.php:163` |
| F-08 | Medium | Email editable locally under SSO; in-app delivery matches by email and can drift from InfoDot | `update-profile-information-form.blade.php:64` |
| F-09 | Low | Bell notifications link nowhere | `notification-bell.blade.php:23` |
| U-01 | **High** | The landing page promises SMS, push, schedules, webhooks and "the whole journey to delivery", which the product does not provide (see F-01, F-02, F-07) | `welcome.blade.php:13,158-160,236` |
| U-02 | Medium | Rule help text sends customers to an internal `wiki.md` | `rule-manager.blade.php:52` |
| U-03 | Low | The local login view has no "Sign in with InfoDot" path (live redirects, so only off-SSO installs) | `auth/login.blade.php` |
| U-04 | Low | Generic "Toggle" buttons beside a status, while Connected apps uses a switch | `channel-manager.blade.php:73` |
| U-05 | Low | Editing a rule does not move focus or scroll to the form | `rule-manager.blade.php:88` |
| U-06 | Low | Profile and team pages are stock gray/indigo Jetstream inside the Dot shell | `profile/show.blade.php` |

### Accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| A-01 | Medium | Profile, team and team-create pages have no h1 | `profile/show.blade.php:3` |
| A-02 | Medium | Bell panel: no role, label or `aria-controls`; focus not moved; rows are `div role=button` | `notification-bell.blade.php:1-23` |
| A-03 | Low | Status filter has only an `aria-label`; some selects rely on placeholder text | `notification-center.blade.php:25` |
| A-04 | Low | AI "Generating…" text has no live region | `template-editor.blade.php:33-34` |
| A-05 | Low | Jetstream indigo focus ring and gray text on the dark login card | `auth/login.blade.php:38` |

### Performance
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | Nothing pruned: every ingest writes an inbound event and a log, forever | grep |
| P-02 | Medium | `ChannelManager::sentByChannel()` aggregates all of a team's sent logs on every render | `ChannelManager.php:52-66` |
| P-03 | Medium | Every minute, every active schedule of every team is loaded and filtered in PHP; `next_run_at` ignored | `DispatchDueSchedules.php:32-60` |
| P-04 | Low | Log search: leading-wildcard `LIKE`, unescaped `%`/`_`, no `(team_id, created_at)` index | `NotificationCenter.php:36-39` |
| P-05 | Low | ~9 queries per ingested event; no `(team_id, trigger_event, is_active)` index on rules | `create_notify_tables.php:36-45` |
| P-06 | Low | Unpaginated rule, template and channel lists (fine at per-team scale) | `RuleManager.php:62-74` |

### Code quality and testing
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-01 | Medium | `AiNotifyService`: raw curl, no timeout or status check, built with `new` inside a request, untested | `AiNotifyService.php:43-64` |
| Q-02 | Medium | Schedule logs omit `rule_id`, `event` and type: bypass rate ceilings, opt-outs and analytics | `DispatchDueSchedules.php:44-52` |
| Q-03 | Low | Rate ceiling is count-then-insert with no lock | `NotifyRule.php:59-66` |
| Q-04 | Low | 57 PHPStan errors, mostly missing relation generics; two real-bug candidates | `NotificationCenter.php:49,70`, `WebhookInboundController.php:129` |
| T-01 | Medium | No browser, accessibility or coverage checks; CI only on SQLite while production uses a server database (to confirm) | `ci.yml` |
| T-02 | Low | 8 skipped Jetstream tests for disabled features | `tests/Feature` |

### Operations
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| O-01 | **High** | PHPStan config broken and not in CI; CI runs no Pint, no dependency audit, no browser or a11y checks | `phpstan.neon.dist:9`, `ci.yml:52-61` |
| O-02 | **High** | The deploy takes no database backup unless the database is SQLite, then migrates anyway; one data migration has an empty `down()` | `deploy.yml:262-269,494` |
| O-03 | Medium | No automatic rollback; a failure after `down` leaves every platform's notifications waiting with no alert | `deploy.yml:274` |
| O-04 | Medium | `/up/realtime` is permanently 503 on cPanel (Reverb cannot run) and reports configuration unauthenticated | `RealtimeHealthController.php:47,78-101` |
| O-05 | Medium | `/up` proves boot only: no database, queue backlog, scheduler heartbeat or failed-job check; no alert reaches a person | `bootstrap/app.php:15` |
| O-06 | Medium | `.env.example` unsafe and stale (debug, local, pgsql, `http://notify.infodot.app`) | `.env.example:2-33` |
| O-07 | Medium | Logs never rotate (`single` recommended in the docs) | `docs/deployment.md:108` |
| O-08 | Low | A push to `main` can cancel the CI run a deploy is waiting on (`cancel-in-progress` on the same group) | `ci.yml:13-15` |
| O-09 | Low | Docs drift: header says the pipeline is inert, queue cron interval, missing `deploy/scheduler.*`, VPS-only unit files | `deploy.yml:7-11`, `docs/deployment.md` |
| O-10 | Low | No `SECURITY.md`, `security.txt` or Dependabot | repo, live 404 |
| O-11 | Medium | Smoke check reads any 200 on app-folder paths as a leak; the host's bot page answers the runner with 200, so the last three releases are red although nothing is exposed (verified from outside). A real failure would not stand out | `deploy.yml` smoke step; runs 45576419795, 45985952634, 46040725407 |

## 5. Remediation plan (one PR per phase; merge on green CI with the owner's go-ahead; deploy one at a time after a verified backup)

Before every deploy: InfoDot `backups.yml` with `mode=run keys=notify`, then `mode=verify keys=notify` (run `mode=inventory` once to
confirm the key `notify` and the database engine). After every deploy: `/up` 200, `/login` → `/sso/login`, unsigned ingest 401, one
signed test event from a staging secret delivered end to end, and a Sheet/Projects send checked. The callers' signature format must
stay backward compatible: every signing change is additive and accepted alongside the old one until each caller is updated.

| Phase | Scope | Findings | Done when |
| --- | --- | --- | --- |
| **EA-1** Caller authentication and least privilege | Bind each platform credential to the companies entitled to that platform (InfoDot entitlement, cached, fail-closed for ingest); recipients limited to company members unless the event is catalogued as external; channel override limited to the rule's channel type; rule match includes the platform; inbound webhook timestamp + replay store + redaction + member-only recipients; signature covering method and path with a two-key rotation window; IPv6 SSRF ranges; security headers and nonce CSP; dependency updates and a `composer audit` gate | S-01..S-07, S-10, S-11, S-15, S-16, S-08 | Regression test per finding; live headers present; signed ingest from each existing caller still accepted |
| **EA-2** Delivery reliability | Event row and routing in one transaction plus a sweeper for stranded `received` events; Sheet and Projects events catalogued with default rules and filtered data; mutex expiry; SMTP 5xx permanent; schedule and webhook logs rendered with event, type and rule; caller cannot claim `security`; jobs stay in the essential cron list (test asserts it); scheduler heartbeat | R-01..R-08, E-02, Q-02, Q-03 | Failure-injection tests; essential list test non-empty and covering delivery; a Sheet mention delivered end to end in a test |
| **EA-3** Email and POPIA | Branded HTML + plain-text transactional layout with origin line; signed unsubscribe and `List-Unsubscribe` (+ one-click POST) with a suppression list that works for recipients without an account; bounce/complaint classification; safe `From` default; retention with pruning (window set by the owner); redacted previews; data export; privacy and cookie policies corrected | E-01, E-03, E-04, R-04, D-01..D-04 | Mail tests per class; live test send to the owner's address (with the owner's yes); policy reviewed by the owner |
| **EA-4** Functional completeness | Channel configuration (URLs through `UrlGuard`, secrets encrypted), a "Send test" action, SMS/Push hidden until a provider exists, manual template editing, AI errors shown, SSO-aware profile (no password prompts, email from InfoDot), screens or honest removal for schedules, webhooks, batches and preferences, bell links, landing copy matched to the product | F-01..F-09, U-01..U-03 | Every visible control does what it says (browser journey per screen) |
| **EA-5** UX and accessibility | Design pass through the installed skills inside the Dot control-room direction (Impeccable before done): Jetstream pages on Dot tokens, switches, focus management, bell panel semantics, headings, live regions; rendered checks at 375/768/1280 in light and dark; axe in CI | U-04..U-06, A-01..A-05, T-01 (a11y part) | axe 0 serious; keyboard pass recorded; screenshots in the PR |
| **EA-6** Performance | Indexes (rules, logs by created_at), schedule loop on `next_run_at`, cached channel stats, escaped search; measured ingest and page timings and a controlled load test of ingest on a non-production copy | P-01..P-06 | Before/after numbers recorded |
| **EA-7** CI, operations and code quality | PHPStan fixed and gated (baseline may not grow), Pint and audits in CI, a MySQL/Postgres CI job, Dependabot, `SECURITY.md`, `security.txt`; deploy takes a database dump before migrating; smoke check tests bodies, not just status; `/up` checks database, queue backlog and heartbeat; `/up/realtime` gated; daily log rotation; safe `.env.example`; docs corrected; AI service hardened and tested | O-01..O-11, Q-01, Q-04, T-01, T-02, S-12..S-14 | Green deploy with a meaningful smoke check; PHPStan 0 new |
| **EA-8** Independent re-score | Fresh reviewers with no access to this report's conclusions re-score every area from code, tests and the live site; fixes for what they find; final report `EA_FINAL_REPORT.md` | all | Score with evidence; no Critical or High open |

Order rationale: EA-1 and EA-2 first because they protect every other platform (abuse of the shared mailer, silent loss of their
notifications). Each fix is checked for new problems (the Dot.Design lesson: a fix that held a SQLite write lock broke concurrent
saves), so EA-2's transaction will be tested under concurrent ingest.

## 6. Owner items (not done by this programme)

1. **DNS:** DMARC to `p=quarantine` with a `rua` reporting address once reports are clean; SPF from `~all` to `-all` after checking
   every sender (cPanel host, any provider).
2. **Host `.env`:** confirm `MAIL_FROM_ADDRESS=no-reply@infodot.co.za`, `MAIL_MAILER=smtp`, `BROADCAST_CONNECTION=log`,
   `APP_ENV=production`, `LOG_STACK=daily`; confirm `NOTIFY_INGEST_SECRET_SHEET` and `NOTIFY_INGEST_SECRET_PROJECTS` are set and match
   the callers' `NOTIFY_INGEST_SECRET`.
3. **Decisions:** retention window for delivery logs and inbound payloads (proposal: 90 days for logs, 30 days for payloads);
   whether the retention prune may run under the essential-only cron order (it sends nothing, but it is how POPIA retention is met);
   whether entitlement should fail closed when InfoDot does not answer (S-09); the exact legal entity name for the policy.
4. **Live test send:** one controlled send to the owner's own address after EA-2/EA-3 deploy (needs the owner's yes).
5. **Uptime monitor** on `/up` (after EA-7 makes it meaningful), and a restore drill for Notify's database.
6. **Branch protection** on `main` (required checks) once the EA-7 CI gates exist.
