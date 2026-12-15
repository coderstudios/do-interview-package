<?php

namespace CoderStudios\DoInterview;

use CoderStudios\DoInterview\Console\EndOverdueSessions;
use CoderStudios\DoInterview\Console\PruneContent;
use CoderStudios\DoInterview\Console\ReportCosts;
use CoderStudios\DoInterview\Console\WritePendingBriefs;
use CoderStudios\DoInterview\Console\WritePendingDebriefs;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Contracts\ResearchProvider;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Documents\ReaderProcess;
use CoderStudios\DoInterview\Events\SessionAbandoned;
use CoderStudios\DoInterview\Events\SessionCompleted;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Reasoning\ProfiledReasoning;
use CoderStudios\DoInterview\Reasoning\ReasoningManager;
use CoderStudios\DoInterview\Research\ProfiledResearch;
use CoderStudios\DoInterview\Research\ResearchManager;
use CoderStudios\DoInterview\Sessions\DenyAllGate;
use CoderStudios\DoInterview\Sessions\MonthlyAllowanceGate;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Support\WebSocket\StreamWebSocketConnector;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketConnector;
use CoderStudios\DoInterview\Voice\VoiceManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Factory as ViewFactory;

final class DoInterviewServiceProvider extends ServiceProvider
{
    public const EXAMPLES = __DIR__.'/../resources/examples';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/do-interview.php', 'do-interview');

        // The examples path is added here, not in the config file: a host's published copy of the
        // config lives in its own config/ folder, where __DIR__ would point somewhere else.
        $this->app->singleton(ContentRepository::class, fn ($app) => new ContentRepository([
            ...array_values((array) $app['config']->get('do-interview.content.paths', [])),
            ...($app['config']->get('do-interview.content.examples', true) ? [self::EXAMPLES] : []),
        ]));
        $this->app->bind(WebSocketConnector::class, StreamWebSocketConnector::class);
        $this->app->singleton(VoiceManager::class, fn ($app) => new VoiceManager($app));
        $this->app->bind(VoiceProvider::class, fn ($app) => $app->make(VoiceManager::class)->driver());
        $this->app->singleton(ReasoningManager::class, fn ($app) => new ReasoningManager($app));
        $this->app->bind(ReasoningProvider::class, ProfiledReasoning::class);
        $this->app->singleton(ResearchManager::class, fn ($app) => new ResearchManager($app));
        $this->app->bind(ResearchProvider::class, ProfiledResearch::class);
        // Nobody may have an interview until the host binds a gate of its own. bindIf, so a host
        // whose provider registered first keeps its gate.
        $this->app->bindIf(SessionGate::class, DenyAllGate::class);
        // Uploaded files are read in a process of their own, with these limits.
        $this->app->bind(ReaderProcess::class, fn () => new ReaderProcess(
            is_string($php = config('do-interview.intake.upload.php')) && $php !== '' ? $php : null,
            (float) config('do-interview.intake.upload.seconds', 15),
            (string) config('do-interview.intake.upload.memory', '256M'),
        ));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'do-interview');

        // Prompt templates resolve from the host's content paths first (ContentRepository).
        $this->callAfterResolving('view', function (ViewFactory $view) {
            $view->addNamespace('do-interview-prompts', $this->app->make(ContentRepository::class)->promptPaths());
        });

        // Sessions are recorded in the host's database (tables prefixed iv_). A host that publishes
        // the migrations to edit them sets do-interview.migrations to false, or they would run twice.
        if (config('do-interview.migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        // The backstop of the server-side stop. It needs the host's scheduler to be running.
        // The feedback command is the backstop for the job that writes a debrief, and makes the
        // second attempt after a failure. It can run for minutes, so it never runs twice at once.
        // The briefs command is the same for the job that writes an interview's questions.
        // The prune command deletes interview content on its date. Nothing else does.
        $this->commands([EndOverdueSessions::class, PruneContent::class, ReportCosts::class, WritePendingBriefs::class, WritePendingDebriefs::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command(EndOverdueSessions::class)->everyMinute()->withoutOverlapping(5);
            $schedule->command(WritePendingBriefs::class)->everyMinute()->withoutOverlapping(15);
            $schedule->command(WritePendingDebriefs::class)->everyMinute()->withoutOverlapping(30);
            $schedule->command(PruneContent::class)->everyTenMinutes()->withoutOverlapping(30);
        });

        // The monthly allowance gate gives a session back if it never got going. Heard for every
        // session, whichever gate the host uses: one that gate never counted has no row.
        Event::listen([SessionCompleted::class, SessionAbandoned::class], [MonthlyAllowanceGate::class, 'sessionEnded']);

        // The one place that decides who may see an interview and its feedback: by default, only
        // the person it belongs to. A host that defines this ability itself (for team members,
        // say) replaces this rule.
        if (! Gate::has('do-interview.view')) {
            Gate::define('do-interview.view', fn (?Authenticatable $user, Session|Interview $subject) => $subject instanceof Interview
                ? $subject->isOwnedByUser(SessionOwner::userIdOf($user))
                : $subject->isOwnedBy(new SessionOwner(SessionOwner::userIdOf($user), SessionOwner::fromRequest(request())->guestKey)));
        }

        // Who may delete an interview now, or change whether it is saved: by default, only the
        // person it belongs to, even where a host lets others see it.
        if (! Gate::has('do-interview.manage')) {
            Gate::define('do-interview.manage', fn (?Authenticatable $user, Interview $interview) => $interview->isOwnedByUser(SessionOwner::userIdOf($user)));
        }

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'do-interview-migrations');

        $this->publishes([
            __DIR__.'/../config/do-interview.php' => config_path('do-interview.php'),
        ], 'do-interview-config');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/do-interview'),
        ], 'do-interview-views');

        // A starting point for the host's own scenarios and prompts, to edit and keep private.
        $this->publishes([
            __DIR__.'/../resources/examples' => resource_path('do-interview'),
        ], 'do-interview-content');

        // The page posts its transcript every few seconds. The limit is per session and per person.
        RateLimiter::for('do-interview-transcript', fn (Request $request) => Limit::perMinute(max(1, (int) config('do-interview.transcript.posts_per_minute', 60)))
            ->by($request->route('session').'|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        if (config('do-interview.routes.enabled', false)) {
            RateLimiter::for('do-interview-intake', fn (Request $request) => Limit::perHour(max(1, (int) config('do-interview.intake.per_hour', 10)))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Every start opens a paid provider session.
            RateLimiter::for('do-interview-session', fn (Request $request) => Limit::perHour(max(1, (int) config('do-interview.session.starts_per_hour', 10)))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

            $this->loadRoutesFrom(__DIR__.'/../routes/pipeline.php');
        }

        if (config('do-interview.spike.enabled')) {
            // Every start opens a paid provider session, so starts are rate limited per user.
            RateLimiter::for('do-interview-spike', fn (Request $request) => Limit::perHour(max(1, (int) config('do-interview.spike.starts_per_hour', 10)))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

            $this->loadRoutesFrom(__DIR__.'/../routes/spike.php');
        }
    }
}
