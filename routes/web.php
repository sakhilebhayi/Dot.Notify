<?php

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\RealtimeHealthController;
use App\Http\Controllers\SchedulerHealthController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\WebhookInboundController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Models\NotifyBatch;
use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifyTemplate;
use App\Support\DashboardAttention;
use App\Support\HeaderSearch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])
    ->middleware('throttle:10,1')
    ->name('ecosystem.auth');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

Route::get('/', fn () => view('welcome'));

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively (registered at /terms-of-service and /privacy-policy, reading resources/markdown/
// terms.md and policy.md). There's no Jetstream equivalent for a Cookie Policy, so this one is
// wired by hand, following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

// Inbound webhook receiver — deliberately outside the auth:sanctum/session
// group below. Callers are external systems (Stripe, GitHub, etc.), not
// logged-in users; they authenticate via the {token} + X-Dot-Signature
// HMAC scheme inside WebhookInboundController, not Sanctum/session auth.
// Rate-limited since it's unauthenticated-by-design and a target for abuse.
Route::post('/webhooks/{token}', [WebhookInboundController::class, 'receive'])
    ->middleware('throttle:30,1')
    ->name('webhooks.receive');

// EA-3 (E-01): unsubscribe from a company's emails, for anyone (no account needed). The link in every email is
// signed and names the company, the event and a hash of the address. Opening it only asks; the POST records the
// choice (also the one-click POST mail clients send for List-Unsubscribe-Post).
Route::match(['get', 'post'], '/unsubscribe', UnsubscribeController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('notify.unsubscribe');

// Real-time infrastructure health check -- unauthenticated like Laravel's
// own /up, for uptime monitors/load balancers.
Route::get('/up/realtime', [RealtimeHealthController::class, 'check'])
    ->name('health.realtime');

// EA-7 (O-05): is cron running? A warning, not an outage (the cron order can be paused on purpose).
Route::get('/up/scheduler', SchedulerHealthController::class)
    ->name('health.scheduler');

// EA-3 (D-04): a person's own data, outside the company entitlement check (it is theirs, whichever company).
Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'throttle:6,1'])
    ->get('/user/data-export', DataExportController::class)
    ->name('profile.data-export');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-81: the person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED), ahead of the
    // company check, which then reads a company the person still has. The webhook receiver, the unsubscribe link,
    // the ingest API, the health checks and broadcasting auth are deliberately outside.
    FollowBusinessContext::class,
    // R-50: the current company must still hold Dot.Notify. The webhook receiver and the ingest API are outside.
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', function () {
        // currentTeam is null for a user with no team (freshly registered
        // and never created/joined one, or removed from their last team).
        // HasTeamScope's global scope only filters by team_id when
        // Auth::user()->currentTeam is present — with no current team it
        // is a deliberate no-op (see HasTeamScope's docblock), so an
        // unguarded render here wouldn't just be a null-deref, it would
        // silently return every team's NotifyChannel/NotifyLog/
        // NotifyTemplate/NotifyBatch rows. Guard before running any query.
        if (! Auth::user()?->currentTeam) {
            return redirect()->route('teams.create');
        }

        // No explicit team_id filter needed: NotifyChannel/NotifyLog/
        // NotifyTemplate/NotifyBatch's HasTeamScope trait applies it
        // automatically to every query against these models.

        $user = Auth::user();
        $team = $user->currentTeam;
        $canManage = Gate::allows('create', [NotifyChannel::class, $team]);

        $activeChannels = NotifyChannel::where('is_active', true)->count();
        $totalChannels = NotifyChannel::count();
        $activeRules = NotifyRule::where('is_active', true)->count();
        // Only statuses something really produces: sent (the channel accepted
        // it), failed, suppressed (opt-out) and retrying. Nothing reports
        // delivery, opens, clicks or bounces back, so none are shown.
        // EA-6 (P-02): a range, not whereDate(), so the (team_id, status, sent_at) and (team_id, created_at) indexes apply.
        $sentToday = NotifyLog::where('status', 'sent')->whereBetween('sent_at', [today(), today()->endOfDay()])->count();
        $failedToday = NotifyLog::where('status', 'failed')->whereBetween('created_at', [today(), today()->endOfDay()])->count();

        // The one next step, from what this company has really set up. A read-only
        // member (editor, viewer) is never offered a step they would be refused.
        $stage = match (true) {
            $totalChannels === 0 => 'no_channel',
            $activeChannels === 0 => 'channels_off',
            $activeRules === 0 => 'no_rule',
            default => 'sending',
        };

        $next = match (true) {
            $stage === 'no_channel' && $canManage => ['label' => 'Add a channel', 'url' => route('dashboard', ['start' => 'channel']).'#channels'],
            $stage === 'channels_off' && $canManage => ['label' => 'Switch a channel back on', 'url' => route('dashboard').'#channels'],
            $stage === 'no_rule' && $canManage => ['label' => 'Switch on events', 'url' => route('connected-apps')],
            $stage !== 'sending' => ['label' => 'See what can be sent', 'url' => route('connected-apps')],
            $failedToday > 0 => ['label' => 'Review failed messages', 'url' => route('dashboard', ['status' => 'failed']).'#log'],
            default => ['label' => 'Read the log', 'url' => route('dashboard').'#log'],
        };

        // ?status= opens the log already filtered (the "Review failed messages" step);
        // anything but a real status is ignored.
        $logStatus = in_array(request()->query('status'), ['queued', 'sending', 'retrying', 'sent', 'failed', 'suppressed'], true)
            ? (string) request()->query('status')
            : '';

        return view('dashboard', [
            'firstName' => Str::of((string) $user->name)->trim()->before(' ')->value() ?: 'there',
            'companyName' => $team->name,
            'canManage' => $canManage,
            'stage' => $stage,
            'next' => $next,
            'logStatus' => $logStatus,
            // ?start=channel opens the add-channel form (the "Add a channel" step), for people allowed to use it.
            'openChannelForm' => $canManage && request()->query('start') === 'channel',
            'activeRules' => $activeRules,
            'lastSentAt' => NotifyLog::where('status', 'sent')->max('sent_at'),
            'infodotUrl' => rtrim((string) config('ecosystem.platforms.infodot.url'), '/'),
            'activeChannels' => $activeChannels,
            'totalChannels' => $totalChannels,
            'sentToday' => $sentToday,
            'failedToday' => $failedToday,
            'retrying' => NotifyLog::where('status', 'retrying')->count(),
            // R-51: what is really wrong right now (two of these are new reads, both company-scoped).
            'attention' => DashboardAttention::items($failedToday),
            'suppressed30d' => NotifyLog::where('status', 'suppressed')->where('created_at', '>=', now()->subDays(30))->count(),
            'templateCount' => NotifyTemplate::count(),
            'recentBatches' => NotifyBatch::orderByDesc('created_at')->limit(5)->get(),
        ]);
    })->name('dashboard');

    // The header search's full results page: this company's own messages, rules, channels, templates, batches and
    // events (App\Support\HeaderSearch). Same group, so the same sign-in, verification and entitlement checks.
    Route::get('/search', function () {
        if (! Auth::user()?->currentTeam) {
            return redirect()->route('teams.create');
        }

        return view('search', ['results' => HeaderSearch::run(Auth::user(), (is_string(request()->query('q')) ? request()->query('q') : ''), 20)]);
    })->name('search');

    // Which events each Dot app can send, and which of them this company has switched on.
    Route::get('/connected-apps', function () {
        // Same guard as the dashboard: with no current team the team scope is a no-op.
        if (! Auth::user()?->currentTeam) {
            return redirect()->route('teams.create');
        }

        return view('connected-apps');
    })->name('connected-apps');
});

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::redirect('/register', '/login')->name('register');
}
