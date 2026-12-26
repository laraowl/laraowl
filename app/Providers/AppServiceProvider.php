<?php

namespace App\Providers;

use App\Events\ProjectAlert;
use App\Services\MemberMail;
use App\Services\ThemeService;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View as BladeView;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ThemeService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        View::composer('app', function (BladeView $view): void {
            $themeService = app(ThemeService::class);
            $request = request();
            $appearance = $themeService->resolveAppearance($request);
            $theme = $themeService->resolveTheme($request);

            $view->with([
                'appearance' => $appearance,
                'themeSlug' => $theme['slug'],
                'themeCss' => $themeService->toCss($theme),
            ]);
        });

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
}
