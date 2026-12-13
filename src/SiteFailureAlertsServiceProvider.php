<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts;

use AgencyResourceKeeper\SiteFailureAlerts\Console\CheckCommand;
use AgencyResourceKeeper\SiteFailureAlerts\Console\StatusCommand;
use AgencyResourceKeeper\SiteFailureAlerts\Console\TestMailCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

final class SiteFailureAlertsServiceProvider extends ServiceProvider
{
    /** @var \WeakMap<object,bool>|null Handlers that already count failed e-mails. */
    private static ?\WeakMap $hooked = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/site-failure-alerts.php', 'site-failure-alerts');

        $this->app->singleton(Store::class, function ($app) {
            $dir = config('site-failure-alerts.storage_path') ?: $app->storagePath('app/site-failure-alerts');
            return new Store((string) $dir);
        });
        $this->app->singleton(Readings::class, fn ($app) => new Readings($app, $app->make(Store::class)));
        $this->app->singleton(Watch::class, fn ($app) => new Watch($app->make(Readings::class), $app->make(Store::class)));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/site-failure-alerts.php' => config_path('site-failure-alerts.php'),
        ], 'site-failure-alerts-config');

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCommand::class, StatusCommand::class, TestMailCommand::class]);
        }

        if (!config('site-failure-alerts.enabled', true)) {
            return;
        }

        // Every failed e-mail send that reaches the exception handler is counted (the time only).
        $this->callAfterResolving(ExceptionHandler::class, function ($handler): void {
            $target = self::reportableHandler($handler);
            if ($target === null) {
                return;
            }
            // The container may hand the same handler over more than once: count each failure once.
            self::$hooked ??= new \WeakMap();
            if (isset(self::$hooked[$target])) {
                return;
            }
            self::$hooked[$target] = true;
            $target->reportable(function (TransportExceptionInterface $e): void {
                $this->app->make(Store::class)->recordMailFailure(time());
            });
        });

        // The scheduler beats every minute and runs the checks every 15 minutes.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => $this->app->make(Store::class)->beat(time()))
                ->everyMinute()
                ->name('site-failure-alerts:heartbeat');
            $schedule->call(fn () => $this->app->make(Watch::class)->run('scheduler'))
                ->everyFifteenMinutes()
                ->name('site-failure-alerts:check');
        });

        // If the scheduler itself has stopped, a normal web request notices — after the response.
        if (!$this->app->runningInConsole()) {
            $this->app->terminating(function (): void {
                $this->webFallback();
            });
        }
    }

    /**
     * The application's handler, or the one a decorator wraps (some console packages wrap the
     * handler in an adapter that only forwards report()).
     */
    private static function reportableHandler(object $handler): ?object
    {
        if (method_exists($handler, 'reportable')) {
            return $handler;
        }
        try {
            foreach ((new \ReflectionObject($handler))->getProperties() as $p) {
                $p->setAccessible(true);
                $v = $p->isInitialized($handler) ? $p->getValue($handler) : null;
                if (is_object($v) && $v instanceof ExceptionHandler && method_exists($v, 'reportable')) {
                    return $v;
                }
            }
        } catch (Throwable) {
            // fall through
        }
        return null;
    }

    private function webFallback(): void
    {
        try {
            $every = (int) config('site-failure-alerts.web_fallback_minutes', 15);
            if ($every <= 0) {
                return;
            }
            $store  = $this->app->make(Store::class);
            $marker = $store->path('web_check');
            $now    = time();
            if (is_file($marker) && filemtime($marker) > $now - $every * 60) {
                return; // looked recently
            }
            $watch    = $this->app->make(Watch::class);
            $settings = $watch->settings();
            $beat     = $store->lastBeat();
            if ($beat !== null && $now - $beat < $settings['scheduler_minutes'] * 60) {
                return; // the scheduler is alive and runs the checks itself
            }
            @touch($marker, $now);
            // A web request does not open the home page itself (a single-process server would wait on itself).
            $watch->run('web', $now, ['home']);
        } catch (Throwable) {
            // Never break the application for a watch.
        }
    }
}
