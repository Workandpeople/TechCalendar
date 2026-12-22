<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Models\DossierActivity;
use App\Models\DossierDocument;
use App\Models\DossierOperation;
use App\Models\TechnicianIncident;
use App\Observers\AppointmentChangeObserver;
use App\Observers\AppointmentStatusChangeObserver;
use App\Observers\PortalNotificationObserver;
use App\Observers\TechnicianIncidentObserver;
use App\Services\ApplicationSettings;
use App\Services\Crm\DossierGlobalPlusLimit;
use App\Services\Crm\DossierMailLimit;
use App\Services\FrenchMailNotifications;
use App\Services\GlobalMailConfiguration;
use App\Services\IgnGeography;
use App\Services\Simulation\SimulationSafety;
use App\Services\Support\ErrorPages;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Mime\Address;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(IgnGeography::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DossierGlobalPlusLimit::register();
        DossierMailLimit::register();
        Password::defaults(fn (): Password => Password::min(8)->mixedCase()->numbers());
        FrenchMailNotifications::register();
        Appointment::observe(AppointmentChangeObserver::class);
        TechnicianIncident::observe(TechnicianIncidentObserver::class);
        DossierActivity::observe(AppointmentStatusChangeObserver::class);
        foreach ([DossierActivity::class, DossierDocument::class, DossierOperation::class] as $model) {
            $model::observe(PortalNotificationObserver::class);
        }
        $handler = $this->app->make(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $handler->respondUsing(static fn ($response, $exception, $request) => app(ErrorPages::class)->render($response, $exception, $request));
        }

        Event::listen(MessageSending::class, static function (MessageSending $event): void {
            if (config('crm.v2_enabled') && ($address = config('mail.from.address'))) {
                $event->message->from(new Address($address, config('mail.from.name') ?: 'Genius Contrôle'));
                $event->message->replyTo($address);
            }
        });

        Queue::before(static fn () => app(GlobalMailConfiguration::class)->refresh());

        if (! config('mail.delivery_enabled')) {
            Event::listen(MessageSending::class, static fn () => false);
        }

        if ($this->app->environment('production', 'demo')) {
            URL::forceScheme('https');
        }

        try {
            app(ApplicationSettings::class)->applyToConfig();
        } catch (Throwable) {
            // Fallback .env: settings DB must never block application boot.
        }

        app(SimulationSafety::class)->boot();

        if (IgnGeography::enabled()) {
            config(['services.mapbox.token' => null]);
        }
    }
}
