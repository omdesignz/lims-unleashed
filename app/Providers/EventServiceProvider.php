<?php

namespace App\Providers;

use App\Events\AnalysisResultsApproved;
use App\Events\AnalysisResultsInserted;
use App\Events\AnalysisResultsValidated;
use App\Events\AnalysisResultsVerified;
use App\Events\CollectionProcessed;
use App\Events\CounterAnalysisResultsApproved;
use App\Events\CounterAnalysisResultsInserted;
use App\Events\CounterAnalysisResultsVerified;
use App\Events\InventoryOrderUpdatedEvent;
use App\Events\OrderDeliveredEvent;
use App\Events\ReagentConsumed;
use App\Events\StockUpdated;
use App\Listeners\FeedControlCharts;
use App\Listeners\GenerateAnalysisReportDocument;
use App\Listeners\PublishValidatedResultIntegrations;
use App\Listeners\SendOperationalEventNotification;
use App\Listeners\UpdateLastLoginTime;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\MicrosoftExtendSocialite;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\CleanupWasSuccessful;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],

        AnalysisResultsValidated::class => [
            GenerateAnalysisReportDocument::class,
            PublishValidatedResultIntegrations::class,
            SendOperationalEventNotification::class,
        ],
        AnalysisResultsInserted::class => [SendOperationalEventNotification::class],
        AnalysisResultsVerified::class => [SendOperationalEventNotification::class],
        AnalysisResultsApproved::class => [SendOperationalEventNotification::class, FeedControlCharts::class],
        CounterAnalysisResultsInserted::class => [SendOperationalEventNotification::class],
        CounterAnalysisResultsVerified::class => [SendOperationalEventNotification::class],
        CounterAnalysisResultsApproved::class => [SendOperationalEventNotification::class, FeedControlCharts::class],
        CollectionProcessed::class => [SendOperationalEventNotification::class],
        InventoryOrderUpdatedEvent::class => [SendOperationalEventNotification::class],
        OrderDeliveredEvent::class => [SendOperationalEventNotification::class],
        StockUpdated::class => [SendOperationalEventNotification::class],
        ReagentConsumed::class => [SendOperationalEventNotification::class],
        Login::class => [
            UpdateLastLoginTime::class,
        ],
        SocialiteWasCalled::class => [MicrosoftExtendSocialite::class],
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        Event::listen([BackupWasSuccessful::class, CleanupWasSuccessful::class], function (BackupWasSuccessful|CleanupWasSuccessful $event): void {
            Cache::forget('backups-'.$event->diskName);
            Cache::forget('backup-statuses');
        });
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
