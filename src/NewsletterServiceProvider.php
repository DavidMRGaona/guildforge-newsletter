<?php

declare(strict_types=1);

namespace Modules\Newsletter;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Knowledge\Contracts\KnowledgeCapabilityInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\DTOs\SlotRegistrationDTO;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\Events\RegistrationFieldsSubmitted;
use App\Domain\Events\UserEmailVerified;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Modules\Newsletter\Application\Services\ConnectionHealthInterface;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\ProfileNewsletterServiceInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Console\Commands\CheckConnectionCommand;
use Modules\Newsletter\Console\Commands\FinishErasuresCommand;
use Modules\Newsletter\Console\Commands\ForgetRegistrationChoicesCommand;
use Modules\Newsletter\Filament\Pages\NewsletterSettingsPage;
use Modules\Newsletter\Filament\SiteBlocks\SubscribeSiteBlock;
use Modules\Newsletter\Infrastructure\Analytics\NewsletterUsageEvents;
use Modules\Newsletter\Infrastructure\Knowledge\NewsletterAvailableCapability;
use Modules\Newsletter\Infrastructure\Legal\NewsletterPolicyPieces;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\PersonalData\RegistrationChoicePersonalDataSource;
use Modules\Newsletter\Infrastructure\PersonalData\SubscriptionPersonalDataSource;
use Modules\Newsletter\Infrastructure\Providers\ConfiguredNewsletterProvider;
use Modules\Newsletter\Infrastructure\Providers\NewsletterProviderFactory;
use Modules\Newsletter\Infrastructure\Registration\SubscribeAfterRegistration;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnceVerified;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnRegistrationField;
use Modules\Newsletter\Infrastructure\Services\CacheSubscribeFailureCounter;
use Modules\Newsletter\Infrastructure\Services\ConnectionHealth;
use Modules\Newsletter\Infrastructure\Services\NewsletterAvailability;
use Modules\Newsletter\Infrastructure\Services\ProfileNewsletterService;
use Modules\Newsletter\Infrastructure\Services\QueuedSubscriptionRequester;
use Modules\Newsletter\Infrastructure\Settings\ModuleNewsletterSettingsRepository;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Newsletter of the association: subscription to a Mailchimp list from the web.
 *
 * The site never stores subscribers: every question goes to the provider (NewsletterProviderInterface)
 * and every surface asks NewsletterAvailabilityInterface before showing itself.
 */
final class NewsletterServiceProvider extends ModuleServiceProvider
{
    /** Mail and bell category of the notice that Mailchimp stopped working */
    public const string MAIL_PROVIDER_DOWN = 'newsletter.provider-down';

    /** Mail and bell category of the subscribers the provider still has to delete */
    public const string MAIL_ERASURES_WAITING = 'newsletter.erasures-waiting';

    public function moduleName(): string
    {
        return 'newsletter';
    }

    public function register(): void
    {
        parent::register();

        // Scoped: read and decrypted once per request or queued job (save() drops the copy)
        $this->app->scoped(NewsletterSettingsRepositoryInterface::class, ModuleNewsletterSettingsRepository::class);
        $this->app->bind(NewsletterProviderFactoryInterface::class, NewsletterProviderFactory::class);
        // Asks the repository on every call, so a long-running worker never keeps an old key
        $this->app->bind(NewsletterProviderInterface::class, ConfiguredNewsletterProvider::class);
        $this->app->scoped(NewsletterAvailabilityInterface::class, NewsletterAvailability::class);
        $this->app->bind(SubscriptionRequesterInterface::class, QueuedSubscriptionRequester::class);
        $this->app->bind(ProfileNewsletterServiceInterface::class, ProfileNewsletterService::class);
        $this->app->bind(ConnectionHealthInterface::class, ConnectionHealth::class);
        // The default cache store, shared by every worker
        $this->app->bind(SubscribeFailureCounterInterface::class, static fn ($app): CacheSubscribeFailureCounter => new CacheSubscribeFailureCounter(
            $app->make(CacheFactory::class)->store(),
        ));
    }

    public function boot(): void
    {
        parent::boot();

        $this->registerRateLimiters();
        $this->shareProfileSection();
        $this->registerConnectionCheck();

        // Queued and after the commit (core#699); the listener never runs inside the registration
        Event::listen(RegistrationFieldsSubmitted::class, SubscribeAfterRegistration::class);
        // Whoever ticked the box joins the list once their address is verified, never before (#39)
        Event::listen(UserEmailVerified::class, SubscribeOnceVerified::class);
    }

    /**
     * @return array<class-string<SubscribeOnRegistrationField>>
     */
    public function registerRegistrationFields(): array
    {
        return [SubscribeOnRegistrationField::class];
    }

    /**
     * The site keeps no subscribers, but it sends them to Mailchimp: that counts as keeping them.
     * What it does keep is who asked for it on registering, until they verify their address.
     *
     * @return array<class-string<PersonalDataSourceInterface>>
     */
    public function registerPersonalDataSources(): array
    {
        return [SubscriptionPersonalDataSource::class, RegistrationChoicePersonalDataSource::class];
    }

    /**
     * Who the provider still has to be asked to delete, told before the module is turned off or
     * uninstalled (core#1379). Also asked of a module that is off, on a provider never booted: the
     * table and the translations only. One that cannot be read counts too, since it waits all the same.
     *
     * @return list<string>
     */
    public function warningsBeforeRemoval(ModuleRemoval $removal): array
    {
        $waiting = PendingErasureModel::query()->waiting()->count();

        return $waiting === 0
            ? []
            : [trans_choice('newsletter::messages.erasures.removal.'.$removal->value, $waiting, ['count' => $waiting])];
    }

    /**
     * What the privacy policy says about the module (core >= 3.128, core#1278).
     *
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [NewsletterPolicyPieces::class];
    }

    /**
     * The «Boletín» tab of the profile. The status is not part of the page: the section asks for it
     * when it is opened, so the profile never waits for the provider.
     *
     * @return array<SlotRegistrationDTO>
     */
    public function registerSlots(): array
    {
        return [
            new SlotRegistrationDTO(
                slot: 'profile-sections',
                component: 'components/profile/ProfileNewsletterSection.vue',
                module: $this->moduleName(),
                order: 60,
                // visibleKey is read from the slot's props, so it is listed too
                dataKeys: ['profileNewsletter', 'profileNewsletterVisible'],
                profileTab: [
                    'tabId' => 'newsletter',
                    'icon' => 'envelope',
                    'labelKey' => 'newsletter.profile.tabLabel',
                    'visibleKey' => 'profileNewsletterVisible',
                ],
            ),
        ];
    }

    /**
     * What the profile page needs to show the tab: where to ask, and whether to show it at all.
     * Both only on the profile, for a signed-in account, while the newsletter is available and
     * nobody is impersonating (nothing is asked or written then).
     */
    private function shareProfileSection(): void
    {
        $visible = static function (): bool {
            $request = request();

            if ($request->route()?->getName() !== 'profile.show' || auth()->user() === null) {
                return false;
            }

            return ! app(ImpersonationContextInterface::class)->isActive()
                && app(NewsletterAvailabilityInterface::class)->isAvailable();
        };

        Inertia::share('profileNewsletterVisible', static fn (): ?bool => request()->route()?->getName() === 'profile.show' ? $visible() : null);
        Inertia::share('profileNewsletter', static fn (): ?array => $visible() ? [
            'endpoint' => route('newsletter.profile', absolute: false),
            // An address nobody proved theirs is never read or changed (ProfileNewsletterController)
            'verified' => auth()->user()?->hasVerifiedEmail() === true,
            'verifyUrl' => route('verification.notice', absolute: false),
            'signupUrl' => app(NewsletterSettingsRepositoryInterface::class)->get()->signupUrl,
        ] : null);
    }

    /**
     * Only people who can configure the newsletter see the category in their profile. It is optional
     * (mail and bell, each with its switch) and never a digest: an outage is not for tomorrow.
     *
     * @return list<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return [
            MailCategoryDTO::optional(
                key: self::MAIL_PROVIDER_DOWN,
                section: 'newsletter::messages.provider_down.section',
                label: 'newsletter::messages.provider_down.label',
                description: 'newsletter::messages.provider_down.description',
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)
                    ->can($user, NewsletterSettingsPage::PERMISSION),
                icon: 'mail',
                site: true,
            ),
            // Mandatory: a person's data is still where they asked for it not to be
            MailCategoryDTO::mandatory(
                key: self::MAIL_ERASURES_WAITING,
                section: 'newsletter::messages.provider_down.section',
                label: 'newsletter::messages.erasures.label',
                description: 'newsletter::messages.erasures.description',
                reason: 'newsletter::messages.erasures.mandatory_reason',
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)
                    ->can($user, NewsletterSettingsPage::PERMISSION),
                icon: 'mail',
                site: true,
            ),
        ];
    }

    /**
     * Two events, both from the server (core#943): a subscription asked for, with where from, and a
     * cancellation from the profile.
     *
     * @return list<UsageEventDefinitionDTO>
     */
    public function registerUsageEvents(): array
    {
        return NewsletterUsageEvents::definitions();
    }

    /**
     * @return array<class-string<SubscribeSiteBlock>>
     */
    public function registerSiteBlocks(): array
    {
        return [SubscribeSiteBlock::class];
    }

    /**
     * The site guide shows only while the newsletter is on offer (the same rule as every surface).
     *
     * @return array<class-string<KnowledgeCapabilityInterface>>
     */
    public function registerKnowledgeCapabilities(): array
    {
        return [NewsletterAvailableCapability::class];
    }

    public function getSettingsPage(): string
    {
        return NewsletterSettingsPage::class;
    }

    /**
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [NewsletterSettingsPage::class];
    }

    /**
     * Stored as "newsletter:newsletter.configure". No role gets it by default: an admin ticks it
     * in the role editor. Leave out "editor": module permissions go to the roles each association
     * creates (tests/Unit/PermissionSuggestionsTest.php).
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        return [
            new PermissionDTO(
                name: 'newsletter.configure',
                label: __('newsletter::messages.permissions.configure'),
                group: __('newsletter::messages.title'),
                module: $this->moduleName(),
            ),
        ];
    }

    /**
     * Module Vue pages are written to resources/js/pages/Newsletter/ and rendered as
     * "Newsletter/<Page>", inside the core's layout.
     *
     * @return array<PagePrefixDTO>
     */
    public function registerPagePrefixes(): array
    {
        return [
            new PagePrefixDTO(prefix: 'Newsletter', module: $this->moduleName(), usesCoreLayout: true),
        ];
    }

    /**
     * The daily check (and one every 30 minutes while it is off): Mailchimp may stop working with nobody subscribing (a revoked key, a deleted
     * list). The failed subscriptions ask for another one sooner (ConnectionHealthInterface).
     */
    private function registerConnectionCheck(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CheckConnectionCommand::class, FinishErasuresCommand::class, ForgetRegistrationChoicesCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // The scheduler runs in the display zone (app.schedule_timezone): early morning there
            $schedule->command('newsletter:check-connection')
                ->dailyAt('06:30')
                ->withoutOverlapping(10);

            // While the newsletter is off because of a failed check (or an unreachable provider
            // awaits confirmation) it comes back as soon as Mailchimp does; otherwise it does nothing
            $schedule->command('newsletter:check-connection --recheck')
                ->everyThirtyMinutes()
                ->withoutOverlapping(10);

            $schedule->command('newsletter:finish-erasures')
                ->hourlyAt(20)
                ->withoutOverlapping(120);

            $schedule->command('newsletter:forget-registration-choices')
                ->dailyAt('04:50');
        });
    }

    /**
     * Subscriptions per IP: enough for a household sharing a connection, too few to fill the list
     * with made-up addresses or to flood someone's inbox with confirmations. Over the limit, a
     * translated message, never an error page.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('newsletter-subscribe', static function (Request $request): Limit|array {
            // Laravel runs the limit before the route's other middleware: while the newsletter is
            // not available, let EnsureNewsletterIsAvailable answer the same 404 to everyone
            if (! app(NewsletterAvailabilityInterface::class)->isAvailable()) {
                return Limit::none();
            }

            $ip = $request->ip() ?? 'unknown';
            $tooMany = static function (Request $request, array $headers): HttpResponse {
                $message = (string) __('newsletter::messages.subscribe.errors.too_many_attempts');

                if ($request->header('X-Inertia') === null && $request->expectsJson()) {
                    return response()->json(['message' => $message], 429, $headers);
                }

                return back()->withErrors(['email' => $message]);
            };

            // Distinct keys: limits sharing a key would share one counter
            return [
                Limit::perMinute(5)->by('newsletter-minute|'.$ip)->response($tooMany),
                Limit::perHour(20)->by('newsletter-hour|'.$ip)->response($tooMany),
            ];
        });

        // The profile section, per account: reading is cheap and remembered, changing is not
        RateLimiter::for('newsletter-profile', static function (Request $request): Limit {
            if (! app(NewsletterAvailabilityInterface::class)->isAvailable()) {
                return Limit::none();
            }

            $who = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            $tooMany = static fn (Request $request, array $headers): HttpResponse => response()->json([
                'message' => (string) __('newsletter::messages.profile.errors.too_many_attempts'),
            ], 429, $headers);

            return $request->isMethodSafe()
                ? Limit::perMinute(30)->by('newsletter-profile-read|'.$who)->response($tooMany)
                : Limit::perMinute(6)->by('newsletter-profile-write|'.$who)->response($tooMany);
        });
    }
}
