<?php

namespace App\Providers;

use App\Events\ProjectAlert;
use App\Services\MemberMail;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureTrustedProxy();

        Event::listen(ProjectAlert::class, MemberMail::class);
        Event::listen(QueueBusy::class, function ($event) {
            logger()->warning('Queue backlog threshold reached', [
                'connection' => $event->connectionName,
                'queue' => $event->queue,
                'size' => $event->size,
            ]);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Trust the scheme forwarded by the configured reverse proxy.
     */
    protected function configureTrustedProxy(): void
    {
        if ($proxy = config('laraowl.trusted_proxy')) {
            TrustProxies::at($proxy);
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_PROTO);
        }
    }
}
