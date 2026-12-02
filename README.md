<div align="center">

<img src="public/images/logo.png" alt="Dot.Notify" width="180" />

<br /><br />

**Send, track, and optimise notifications across email, SMS, push, and Slack.**

<br />

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white) ![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white) ![Livewire](https://img.shields.io/badge/Livewire-3-FB70A9?style=flat-square) ![SQLite](https://img.shields.io/badge/SQLite-WAL-003B57?style=flat-square&logo=sqlite&logoColor=white)

<br /><br />

**Part of the [InfoDot Ecosystem](https://github.com/sakhileb/InfoDot)** &nbsp;·&nbsp; `notify.infodot.co.za`

</div>

---

## What is Dot.Notify?

Dot.Notify is the notification management platform in the InfoDot ecosystem. Teams configure delivery channels, build message templates with AI assistance, set event-triggered routing rules, and track every notification from queue to send. Other Dot apps can call it over a signed server-to-server API.

## Core Features

- Multi-channel delivery — email, webhook, Slack and in-app. SMS and push are recognised channel types with no provider behind them: a message sent to one fails with that reason
- Template builder with {{ variable }} interpolation
- AI template generation — describe the notification, get copy in seconds (falls back to a deterministic stub if no API key is configured)
- Rules (`NotifyRule`, managed on the dashboard) map a trigger event to a channel and a template, with an optional rate ceiling and optional conditions on the event's own values (`{"amount_gt": 100}`, `{"status": "overdue"}`)
- Delivery log — audit trail with status per recipient (queued, sending, retrying, sent, failed, suppressed), searchable by recipient/subject and filterable by status. Notify records that a channel accepted a message; it does not receive opens, clicks, bounces or inbox-delivery confirmations, and does not show them
- Service ingest API — `POST /api/ingest/events`, signed per calling platform, idempotent, rate limited; routes through the company's existing rules, templates and channels
- Event catalogue — the 17 events the Dot apps send, each with a default email and the only data keys it may carry; a company switches them on from the Connected apps page (see below)
- Queued delivery — retries with exponential backoff, row claim so a crash cannot double-send, opt-outs enforced
- Secrets encrypted at rest (channel config, webhook signing secrets); outbound webhook/Slack calls block private networks
- User preference opt-outs per notification type, and per catalogued event, on a channel are enforced at send time (security notices are always sent); there is no UI to edit them yet
- Batches (`NotifyBatch`) exist in the schema and the dashboard, but nothing in the app creates or sends one yet; see Roadmap
- Inbound webhooks (`NotifyWebhook`): `POST /webhooks/{token}`, signed with `X-Dot-Signature` (HMAC, five-minute window, each signature accepted once), mapped to a rule through the webhook's event map. There is no screen to create or rotate them yet
- In-app self-notifications for this platform's own operators (channel degraded, batch failed)
- Ecosystem SSO from InfoDot hub

## Domain Models

- **NotifyChannel** — configured delivery channel (email, SMS, etc.)
- **NotifyTemplate** — message template with variable support
- **NotifyRule** — trigger-to-channel routing rule
- **NotifyLog** — delivery audit record per recipient (status, attempts, last_error, next_retry_at)
- **NotifyPreference** — per-user opt-in/out by notification type + channel, or by one catalogued event (`event`)
- **NotifyBatch** — bulk send with progress/delivery-rate tracking
- **NotifyWebhook** — inbound webhook endpoint registration (token, signing secret, event map)
- **NotifySchedule** — a recurring send to a fixed list of recipients, run by `notify:dispatch-schedules` in the schedule's own time zone

> Schedules run, but there is no screen to create or edit one yet.

## Roadmap / Known Gaps

- Screens to create schedules and inbound webhooks, and a batch sender (the models and the run paths exist)
- A way to retry a failed message from the log
- Bounce and complaint handling after the mail server has accepted a message
- Knowledge Pack publishing to Dot.Brain (`observation`/`insight`/`outcome`/`incident`) — see `wiki.md` for the target shape

## Event catalogue and enabling events

Dot apps do not invent event names. `config/notify_events.php` (version 2) is the one list of events the apps send to the ingest API, who each one is for, the email each starts from, and the only data keys each may carry. The calling apps are written against exactly these names and keys; to add or rename one, bump `version` and tell the calling apps first. The page **Connected apps** (`/connected-apps`) lists them for every company.

| App | Event | Recipient | Data keys kept |
|---|---|---|---|
| Dot.Tasks | `task.assigned` | user | `task_title`, `board_name`, `assigned_by`, `due_date`, `url` |
| Dot.Tasks | `task.due_soon` | user | `task_title`, `board_name`, `due_date`, `url` |
| Dot.Tasks | `task.escalated` | user | `task_title`, `board_name`, `owner_name`, `url` |
| Dot.Tasks | `task.mentioned` | user | `task_title`, `board_name`, `mentioned_by`, `url` |
| Dot.HR | `leave.requested` | approvers | `employee_name`, `leave_type`, `start_date`, `end_date`, `days`, `url` |
| Dot.HR | `leave.decided` | user | `leave_type`, `start_date`, `end_date`, `decision`, `decided_by`, `url` |
| Dot.HR | `application.received` | approvers | `role_title`, `reference`, `url` |
| Dot.HR | `application.updated` | user | `business_name`, `role_title`, `update`, `url` |
| Dot.HR | `hr.update` | user | `business_name`, `title`, `url` |
| Dot.Auction | `auction.outbid` | user | `auction_title`, `your_bid`, `current_price`, `currency`, `ends_at`, `url` |
| Dot.Auction | `auction.won` | user | `auction_title`, `final_price`, `currency`, `url` |
| Dot.Auction | `auction.sold` | user | `auction_title`, `final_price`, `currency`, `status`, `url` |
| Dot.Auction | `auction.ending_soon` | user | `auction_title`, `current_price`, `currency`, `ends_at`, `url` |
| Dot.Ehail | `ride.accepted` | user | `driver_name`, `vehicle`, `url` |
| Dot.Ehail | `ride.cancelled` | user | `cancelled_by_role`, `reason`, `url` |
| Dot.Ehail | `ride.expired` | user | `url` |
| Dot.Ehail | `driver.application_decided` | user | `decision`, `fleet_name`, `note`, `url` |

`user` is the one person the event is about. `approvers` (leave requests only) are the people who must act on it: the calling app sends one call per approver, with that person as the recipient.

### What a calling app sends

`POST /api/ingest/events`, server to server, JSON body, signed with the platform's own secret (`NOTIFY_INGEST_SECRET_<KEY>` here; the same value in the calling app):

```
X-InfoDot-Timestamp: <unix seconds, within 5 minutes of now>
X-InfoDot-Signature: sha256=<hex hmac_sha256("{timestamp}.{raw body}", platform secret)>
Content-Type: application/json
```

```json
{
  "platform": "tasks",
  "company_uuid": "<the InfoDot company uuid, teams.infodot_team_uuid>",
  "event": "task.assigned",
  "recipient": { "email": "amara@example.co.za" },
  "data": {
    "task_title": "Ship the launch page",
    "board_name": "Launch",
    "assigned_by": "Bongani",
    "due_date": "2026-11-02",
    "url": "https://tasks.infodot.app/boards/4?task=19"
  },
  "idempotency_key": "task.assigned:19:3f9a1c2e:2026-10-18"
}
```

Rules for `data` on a catalogued event (anything not catalogued is accepted as before, unfiltered):

- Only the keys in the table are kept. Anything else is dropped before the event is stored or the email is rendered. The names of dropped keys (never their values) are kept on the stored event as `dropped_data_keys`, so a misspelled key is easy to spot.
- Every value must be a single value: text, a number or true/false. A list or object under an allowed key is refused with `422 {"error":"invalid_request","errors":{"data.<key>":[...]}}`; under an unknown key it is simply dropped.
- Text has control characters and line breaks turned into spaces and is cut to 500 characters (`max_value_length`). Send nothing, or `null`, for a field you do not have: a line of the email whose fields are all empty is left out.
- A key named `url` or ending `_url` must be an absolute `https` URL on the calling platform's own host (the host of that platform's `DOT_<KEY>_URL` in `config/ecosystem.php`, no other port than 443, no user info, at most 2048 characters). Anything else, including `javascript:`, `http:` and links to other hosts, is dropped.
- `leave.requested` never carries a reason: there is no key for it, so one sent anyway is dropped and never stored or emailed.
- A catalogued event is only accepted from the platform that owns it (Dot.HR cannot send `task.assigned`); from another platform it is recorded as `no_rule` and nothing it sent is kept.
- `notification_type` is taken from the catalogue for catalogued events (all `transactional` today); the caller's value is ignored.

**Who may be sent what (EA-1).** Once the signature is proved:

- The company must hold the calling platform, as InfoDot says (`403 {"error":"platform_not_held"}`). When InfoDot does not answer, the event is accepted.
- An event name outside the catalogue belongs to the first platform that sent it (`422 {"error":"event_belongs_to_another_platform"}` for anyone else).
- An event outside the catalogue goes only to someone in the company: a Dot.Notify member with that address, or a person InfoDot confirms when the caller adds `"recipient": {"email": "...", "user_uuid": "<their InfoDot user uuid>"}`. Otherwise `422 {"error":"recipient_not_member"}`; if InfoDot cannot be asked, `503 {"error":"membership_unknown"}` with `Retry-After: 60`, so the calling platform's outbox tries again. Catalogued events (filtered data, links only to the calling platform) may address people outside the company. `NOTIFY_INGEST_RECIPIENTS=any` turns the member check off.
- `channel` may pick another of the company's channels of the same kind as the rule's channel only.
- Optional: send `X-InfoDot-Signature-Version: 2` and sign `"{timestamp}.POST./api/ingest/events.{raw body}"`, so a signature is bound to this endpoint. During a secret change, `NOTIFY_INGEST_SECRET_<KEY>_PREVIOUS` is accepted beside the new one.

**Inbound webhooks (EA-1).** `POST /webhooks/{token}` needs `X-Dot-Timestamp` (unix seconds, within 5 minutes) and `X-Dot-Signature: <hex hmac_sha256("{timestamp}.{raw body}", signing secret)>` (`sha256=` prefix optional). Each signature is accepted once. A webhook may only address a member of the company; secret-looking fields are masked before storage.

Responses are those in `wiki.md` (202/200/401/403/404/422/429/503). `status` is `routed` (queued for delivery), `no_rule` (the company has not switched this event on), `ignored` (the rule's hourly limit) or `failed` (the rule has no usable channel or template).

**Dot.Sheet and Dot.Projects (EA-2).** Every notice they forward (`sheet.mention`, `sheet.approval`, `projects.task_assigned`, `projects.change_submitted`, ...) is covered by one catalogue family each, `sheet.*` and `projects.*`: data is filtered to `business_name`, `workbook_name`/`project_name`, `title` and `url` (the notice's own text is never stored or sent), and the recipient must be a member of the company. A company switches the family on under Connected apps; a rule for one exact event (`sheet.mention`) wins over the family rule. Callers should add `recipient.user_uuid` (the person's InfoDot uuid) so people who have never opened Dot.Notify can be confirmed through InfoDot.

**Idempotency key.** Send the same key for the same thing and a new key for a new thing; a repeat with the same key sends nothing. Build it as `{event}:{subject id}:{recipient hash}:{bucket}`: the event name, the id of the thing it is about (task, leave request, auction, ride, invoice), a short hash of the recipient's email (so each approver of one leave request gets their own message), and a bucket for how often the same event may repeat (a date for a daily reminder, the decision timestamp or version for a decision, nothing extra for a one-off). Keys are unique per company and platform, at most 120 characters.

### How a company turns events on

Nothing is sent for an event until the company switches it on. Three ways, all doing the same thing:

1. **Connected apps** (owner and admin): a switch per event. Editors and viewers see the same page read-only, with no switch.
2. `php artisan notify:enable-defaults {company_uuid} {platform?} {--events=a,b}`: for an operator. With no platform it switches on every catalogued event; `--events` names specific ones.
3. By hand: a `NotifyRule` for the event name under Routing Rules.

Switching an event on creates, once, the company's own copy of the default template (slug `catalogue.<event>`) and an active rule that points at it and at the company's first active email channel. It is safe to repeat. If the company already has a rule for the event it is switched back on as it is; a template that was edited is never overwritten and a channel the company chose is never replaced. Switching an event off only deactivates its rules: nothing is deleted.

If the company has no active email channel yet, the rule is still created but flagged **No email channel yet**: events arrive and are recorded as `failed`, and nothing is sent. Add an email channel, then press "attach it" on the page (or run the command again).

The page also shows, per event, when the company last received it and what happened to it (queued, no rule, held by a rate limit, could not be sent), so an owner can see an app is really calling. An app whose ingest secret is not configured here is marked as not connected.

### Opting out

A recipient who has a Dot.Notify account can switch one event type off per channel type (`NotifyPreference::setForEvent($user, 'task.due_soon', 'email', false)`; rows keep `event = ''` for the older category-wide opt-outs). The send step then marks the notification `suppressed` with the reason. `security` notices are never suppressed, and none of today's events is one. There is no screen for this yet, and email footers do not carry a signed unsubscribe link: both are out of scope for this change, so today an opt-out is recorded by an operator or a future preferences page.

## Responsive shell

The app shell is `resources/views/layouts/app.blade.php`: the shared dot-ui header (`<x-dot.header>`, R-52) over the sidebar. Its styles, with the design tokens, live in `resources/css/notify.css`, built by Vite (`npm run build`). Roboto and the type scale are the shared dot-ui ones (`public/dot-ui/css/dot-roboto.css`, `dot-type.css`, `html.dot-roboto`), self-hosted: no font file, no CDN, no inline script or style in the shell. The design system is recorded in `DESIGN.md` (The Message Pad) and the product context in `PRODUCT.md`.

- **Header:** the logo and platform name, the company name (from 1600px), the search (centred by the header's grid), the Dot Apps switcher, the notification bell and the account menu (profile, team settings, create team, Light / Dark / System, sign out). The page title is the page's own `h1` and the document title; it is not in the bar.
- **Header search:** `App\Livewire\Notify\HeaderSearch` (the live dropdown) and `GET /search?q=` (`search`, the full page) ask `App\Support\HeaderSearch` one question of this company's messages log (recipient, subject, event, status), rules, channels, templates, batches and the events the connected apps can send. Every query carries the current team's id. It never reads a message body, a failure reason or a channel's config. A message result links to `?log=ID` on the dashboard (the existing log selection, which now also opens a message older than the 20 on show); the others link to the dashboard sections or Connected apps. Tests: `tests/Feature/HeaderSearchTest.php`.
- **Breakpoint: 860px**, the header's own. Above it the sidebar is fixed under the header. At or below it (`max-width: 860px`) the sidebar is the phone menu: the header's menu button opens it (dot-ui `drawer-target`, `dot-nav.js` sets `data-dh-open`, draws the scrim, locks the scroll, traps focus), and it also holds the account, the theme and the team switch.
- **Hooks:** the sidebar `#shell-drawer`, its close button `[data-dh-close]`, the header `.dh`, the content `#main`. A closed phone menu is `visibility:hidden`, so it is out of the tab order. Motion is off under `prefers-reduced-motion`.
- **Closing:** Escape, the scrim, the close button, or following a link. Focus returns to the menu button.
- **Theme:** the account menu's Light / Dark / System buttons are dot-ui's; `public/js/notify-shell.js` (a plain file loaded in `<head>`, so there is no flash and no inline script) turns the choice into the pad's `html.dark` class.
- **Jetstream pages** (profile, team) take their Tailwind from `resources/css/jetstream.css` (`tailwind.jetstream.config.js`, preflight off, the dot-ui Roboto preset), which replaced the Tailwind Play CDN script. Guest pages use `resources/css/guest.css` and `app.css`.
- **Content offset:** `--topbar-h` is `--dot-header-h`, and the sidebar sits at `--dot-header-offset`.
- **Page helpers:** `.page` (page padding), `.nf-section` (a ruled section), `.nf-today` (the home page's line of figures), `.two-col` (stacks below 1100px), `.dot-row` / `.dot-row-main` / `.dot-row-actions` (list rows that wrap), `.form-grid-2` / `.form-grid-3` (single column on phones), `.row-action` (touch size on phones).
- **The log on a phone:** every column stays; each message is a stacked row (recipient and status, then event and time).
- **Adding a wide table:** wrap it in `<div class="table-scroll"><table>...</table></div>`. The wrapper scrolls sideways inside its own box and the page never does. Do not set fixed widths on cards or rows; use `min-width:0` and `overflow-wrap:anywhere` for long values.

Tests: `tests/Feature/ResponsiveShellTest.php` and `tests/Feature/R52TypographyAndShellTest.php` pin the markup hooks, Roboto and the no-inline rules. They cannot check appearance; the responsive harness (`~/Dot/r52/harness`) does.

## Home page

`/dashboard` is where people arrive after signing in through InfoDot. It names the person and the company and offers exactly one next step (`data-primary-action`), chosen in `routes/web.php` from what the company has really set up: no channel, add one (`/dashboard?start=channel#channels` opens the form); every channel switched off, switch one back on; no rule switched on, Connected apps; otherwise the log (`/dashboard?status=failed#log` when something failed today). An editor or viewer is never offered a step they would be refused. The latest message, today's figures and each channel's own sending history come only from the company's records. Tests: `tests/Feature/LandingExperienceTest.php`.

## Metrics for Dot.Analytics

Notify also publishes its own numbers. Once a day (03:00 UTC, `notify:publish-metrics`) it queues one signed
snapshot per company to Dot.Analytics' server-to-server ingest (`POST /api/ingest/snapshots`) through
`App\Services\Analytics\AnalyticsClient` and `App\Jobs\SendAnalyticsSnapshot`. A company is a non-personal team
linked to InfoDot (`teams.infodot_team_uuid`); personal and unlinked teams are skipped.

What is sent, and nothing else (Dot.Analytics' `notify` catalogue; counts from the company's delivery log only,
never a recipient, subject, body, event name or error text, and no money, so no `currency`). Windows are UTC, the 7
days ending when the command runs, and a message counts when it reached its outcome rather than when it was queued:

| Key | Meaning |
|---|---|
| `sent_7d` | messages with status `sent` (and the legacy `delivered`/`opened`/`clicked`) whose `sent_at` is in the window. "Sent" means a channel accepted it, as everywhere in this app, not that it reached an inbox |
| `failed_7d` | messages with status `failed` (and legacy `bounced`) that failed in the window. There is no `failed_at` column; failed is terminal, so `updated_at` is when it failed |
| `suppressed_7d` | messages stopped by a recipient's opt-out in the window (same reasoning, `updated_at`) |

Queued, sending and retrying messages have no outcome yet and are counted in none of them. The snapshot is stamped
`taken_at` = the start of the UTC day, so a retry or a second run the same day is the same snapshot upstream
(Dot.Analytics keeps the first one it received for a day).

Nothing is sent until `ANALYTICS_INGEST_URL` (the full URL ending `/api/ingest/snapshots`) **and**
`ANALYTICS_INGEST_SECRET` are set; the secret is the same value as `ANALYTICS_INGEST_SECRET_NOTIFY` in
Dot.Analytics' `.env`, and `ANALYTICS_PLATFORM_KEY` defaults to `notify`. Requests are HMAC-SHA256 signed over
`"{timestamp}.{raw body}"` at send time, time out after 5 seconds, are retried up to 3 times with backoff, never
throw into the app, and stop for 5 minutes (circuit breaker) after 5 failures in a row, so an Analytics outage or a
wrong URL cannot affect delivery. This needs the scheduler (`* * * * * php artisan schedule:run`, already required
for delivery) and a queue worker. Try it safely with `php artisan notify:publish-metrics --dry-run` (prints the
payloads, sends nothing) and `--company=<uuid>`.

## Roles

Access follows the team (company) role. InfoDot is the source of truth and the role is re-applied at every sign-in.

| InfoDot role | Dot.Notify role | Can |
|---|---|---|
| owner, admin | admin (owner for the creator) | everything: create, change, toggle and delete channels, rules, templates, webhooks and schedules; use the AI template generator |
| editor | editor | read only here: the dashboard, the notification log and the channel, template and rule lists; the write and AI controls are not shown |
| viewer | viewer | the same read surface as an editor, nothing more |
| anything else | viewer | an unrecognised InfoDot role gets the least powerful role, never editor |

Channel credentials (the encrypted `config`), webhook signing secrets and message bodies are hidden from every model serialisation and are not rendered for any member. Moving someone to viewer in InfoDot takes effect at their next sign-in. The role matrix is in `tests/Feature/Notify/ViewerRoleMatrixTest.php`.

## Tech Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 13 |
| Language | PHP 8.3+ (CI on 8.4) |
| Frontend | Livewire 3 · Alpine.js 3 · Tailwind CSS |
| Database | SQLite (WAL) in production; its own database, not shared |
| Realtime | Laravel Reverb where a host can run it (not on shared cPanel) |
| Auth | InfoDot central sign-in (OIDC); Sanctum for API tokens |
| AI | Anthropic Claude (`claude-sonnet-4-6`) |
| Storage | Local disk |
| Queue | Database queue, drained by a cron worker |

## Quick Start

```bash
git clone https://github.com/sakhileb/Dot.Notify.git
cd Dot.Notify
cp .env.example .env
composer install
npm install && npm run build
php artisan key:generate
php artisan migrate
php artisan serve
```

> **Sign-in:** people sign in through InfoDot (set the `DOTSSO_*` values; see `docs/deployment.md`). Notify keeps its own database; nothing is shared with InfoDot.

## 🚢 Deployment

### Production Checklist

1. **Set environment**
   ```bash
   APP_ENV=production
   APP_DEBUG=false
   ```

2. **Install dependencies (no dev)**
   ```bash
   composer install --optimize-autoloader --no-dev
   npm ci
   ```

3. **Build frontend assets**
   ```bash
   npm run build
   ```

4. **Cache configuration**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan event:cache
   ```

5. **Run migrations**
   ```bash
   php artisan migrate --force
   ```

6. **Start the queue worker** (use `deploy/queue-worker.service` for systemd or `deploy/queue-worker.supervisord.conf` for Supervisor). Requires `QUEUE_CONNECTION=redis`, matching `.env.production.example`.
   ```bash
   php artisan queue:work redis --tries=3 --timeout=90
   ```

7. **Start the Reverb WebSocket server** (use `deploy/reverb.service` for systemd or `deploy/reverb.supervisord.conf` for Supervisor) -- never run this as a bare foreground command in production, it needs the same process supervision as the queue worker.
   ```bash
   php artisan reverb:start
   ```
   Binds to `REVERB_SERVER_HOST`/`REVERB_SERVER_PORT` (loopback-only by default in `.env.production.example`) -- it is not meant to be reachable directly from the internet. See "WebSocket Reverse Proxy" below for how browsers actually reach it over `wss://`.

### Web Server Configuration

#### Nginx

```nginx
server {
    listen 80;
    server_name your-domain.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    http2 on;
    server_name your-domain.com;
    root /var/www/notify/public;

    ssl_certificate     /etc/letsencrypt/live/your-domain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/your-domain.com/privkey.pem;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    # Only Reverb's client-facing path (/app/{key}, what Echo/pusher-js
    # connects to) is proxied here. Its server-to-server publish API
    # (/apps/{id}/events etc.) is deliberately NOT exposed publicly --
    # config/broadcasting.php's reverb connection talks to it directly over
    # the internal REVERB_SERVER_HOST/PORT instead, so it never needs to be
    # reachable from outside this box.

    # WebSocket Reverse Proxy -- proxies wss://your-domain.com/app/... to the
    # internal reverb:start process (REVERB_SERVER_HOST/PORT, loopback-only
    # by default). The Upgrade/Connection headers are what turn this from a
    # plain HTTP proxy into a WebSocket one; without them the client's
    # protocol upgrade handshake fails and Echo falls back to polling or
    # errors outright. Long read_timeout because these are meant to be
    # long-lived connections, not request/response.
    location /app {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 60s;
    }
}
```

#### Apache

Requires `mod_proxy`, `mod_proxy_wstunnel`, and `mod_ssl` enabled (`a2enmod proxy proxy_wstunnel ssl`).

```apache
<VirtualHost *:80>
    ServerName your-domain.com
    Redirect permanent / https://your-domain.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName your-domain.com
    DocumentRoot /var/www/notify/public

    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/your-domain.com/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/your-domain.com/privkey.pem

    <Directory /var/www/notify/public>
        AllowOverride All
        Require all granted
    </Directory>

    # WebSocket Reverse Proxy -- see the Nginx /app block above for what
    # this achieves and why. ProxyPass's own ws:// scheme (rather than
    # http://) is what makes mod_proxy_wstunnel handle the Upgrade
    # handshake instead of treating this as a normal HTTP proxy.
    ProxyPass        /app ws://127.0.0.1:8080/app
    ProxyPassReverse /app ws://127.0.0.1:8080/app
</VirtualHost>
```

### Real-Time Health Check

`GET /up/realtime` checks broadcasting config, queue connection, and whether `reverb:start` is actually accepting connections -- independently, so it reports which link broke rather than a single healthy/unhealthy bit. See `app/Http/Controllers/RealtimeHealthController.php`.

---

## Ecosystem

**Dot.Notify** is one of **21 platforms** in the InfoDot ecosystem, each with its own database, signed in through InfoDot. Visit [InfoDot](https://github.com/sakhileb/InfoDot) to explore the full platform map.

## License

MIT © [SK Digital / BluPin Incorporated](https://github.com/sakhileb)
