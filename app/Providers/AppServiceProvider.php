<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Models\NotifyChannel;
use App\Models\NotifyRule;
use App\Models\NotifySchedule;
use App\Models\NotifyTemplate;
use App\Models\NotifyWebhook;
use App\Policies\NotifyChannelPolicy;
use App\Policies\NotifyRulePolicy;
use App\Policies\NotifySchedulePolicy;
use App\Policies\NotifyTemplatePolicy;
use App\Policies\NotifyWebhookPolicy;
use App\Services\Notify\UrlGuard;
use App\Support\EssentialCron;
use App\Support\HealthReport;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(UrlGuard::class, fn () => new UrlGuard);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        EssentialCron::listen();

        // /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth
        // before it renders the page: a failing query turns the answer into a 500 (the exception text is never shown).
        // EA-7 (O-05): and a queue whose oldest waiting job has waited past the limit means the worker is not running, so
        // that is a 500 too. The cron heartbeat is a separate warning (/up/scheduler).
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');

            if (HealthReport::queueIsStuck()) {
                throw new RuntimeException('The queue worker has stopped.');
            }
        });

        // R-50: Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        // R-81: and, ahead of it, the follow of the person's companies (Livewire keeps the page's own order, where
        // FollowBusinessContext is before the check). A page without the check carries neither.
        Livewire::addPersistentMiddleware([FollowBusinessContext::class, EnsureCompanyEntitled::class]);

        Gate::policy(NotifyChannel::class, NotifyChannelPolicy::class);
        Gate::policy(NotifyRule::class, NotifyRulePolicy::class);
        Gate::policy(NotifyTemplate::class, NotifyTemplatePolicy::class);
        Gate::policy(NotifyWebhook::class, NotifyWebhookPolicy::class);
        Gate::policy(NotifySchedule::class, NotifySchedulePolicy::class);
    }
}
