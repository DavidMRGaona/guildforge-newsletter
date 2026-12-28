<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Support\ModuleSettingsPages;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery\MockInterface;
use Modules\Newsletter\Application\DTOs\NewsletterSettings;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\ValueObjects\ConnectionCheck;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Filament\Pages\NewsletterSettingsPage;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\NewsletterServiceProvider;
use Modules\Newsletter\Tests\Support\ChangesApplicationKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

final class NewsletterSettingsPageTest extends ModuleTestCase
{
    use ChangesApplicationKey;

    private const string KEY = 'fakemailchimpkeyfakemailchimpkey-us21';

    private const string OTHER_KEY = 'otherfakekeyzzzzotherfakekeyzzzz-us6';

    private const string LIST = 'a1b2c3d4e5';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel(pages: [NewsletterSettingsPage::class]);
        Http::preventStrayRequests();
    }

    public function test_the_provider_declares_the_page_and_registers_it(): void
    {
        $provider = new NewsletterServiceProvider($this->app);

        $this->assertSame(NewsletterSettingsPage::class, $provider->getSettingsPage());
        $this->assertContains(NewsletterSettingsPage::class, $provider->registerFilamentPages());
        $this->assertSame([], $provider->getSettingsSchema());
    }

    public function test_the_page_sits_in_the_settings_cluster_with_its_slot(): void
    {
        $this->assertSame(SettingsCluster::class, NewsletterSettingsPage::getCluster());
        $this->assertSame(115, NewsletterSettingsPage::getNavigationSort());
        $this->assertSame('Boletín', NewsletterSettingsPage::getNavigationLabel());
    }

    public function test_the_module_permission_opens_the_page(): void
    {
        $this->actingAs($this->userWith(NewsletterSettingsPage::PERMISSION));

        $this->assertTrue(NewsletterSettingsPage::canAccess());
        Livewire::test(NewsletterSettingsPage::class)
            ->assertOk()
            ->assertFormFieldExists('provider')
            ->assertFormFieldExists('api_key')
            ->assertFormFieldExists('server')
            ->assertFormFieldExists('list_id')
            ->assertFormFieldExists('consent_text')
            ->assertFormFieldExists('privacy_url');
    }

    public function test_modules_configure_alone_is_not_enough(): void
    {
        $this->actingAs($this->userWith('modules.configure'));

        $this->assertFalse(NewsletterSettingsPage::canAccess());
    }

    public function test_the_module_page_shows_the_button_only_to_those_who_may_enter(): void
    {
        $resolver = $this->app->make(ModuleSettingsPages::class);

        $this->assertNotNull($resolver->pageUrl('newsletter'));

        $this->actingAs($this->userWith('modules.configure'));
        $this->assertNull($resolver->accessibleUrl('newsletter'));

        $this->actingAs($this->userWith(NewsletterSettingsPage::PERMISSION));
        $this->assertNotNull($resolver->accessibleUrl('newsletter'));
    }

    public function test_saving_or_testing_without_the_permission_is_refused(): void
    {
        Http::fake();
        $this->actingAsPanelAdmin();
        $saving = Livewire::test(NewsletterSettingsPage::class)->fillForm(['api_key' => self::KEY]);
        $testing = Livewire::test(NewsletterSettingsPage::class)->fillForm(['api_key' => self::KEY]);

        $this->actingAs($this->userWith('modules.configure'));

        $saving->call('save')->assertForbidden();
        $testing->call('testConnection')->assertForbidden();

        $this->assertNull(DB::table('settings')->where('key', 'module_settings:newsletter')->first());
        Http::assertNothingSent();
    }

    public function test_testing_the_connection_loads_the_lists_to_choose_from(): void
    {
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        $component = Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::KEY])
            ->call('testConnection')
            ->assertHasNoErrors()
            ->assertFormSet(['server' => 'us21'])
            ->assertNotified();

        $this->assertSame([self::LIST => 'Socios', 'zz99yy88xx' => 'Otra'], $component->get('lists'));
        // Testing saves nothing
        $this->assertNull(DB::table('settings')->where('key', 'module_settings:newsletter')->first());
    }

    public function test_testing_with_a_malformed_key_never_calls_mailchimp(): void
    {
        Http::fake();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => 'abc-evil.example.com'])
            ->call('testConnection')
            ->assertHasErrors(['data.api_key']);

        Http::assertNothingSent();
    }

    public function test_saving_with_a_working_connection_marks_it_checked_and_makes_the_newsletter_available(): void
    {
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::KEY])
            ->call('testConnection')
            ->fillForm([
                'list_id' => self::LIST,
                'consent_text' => 'Quiero recibir el boletín por correo.',
                'privacy_url' => 'https://example.com/privacidad',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['api_key' => null]);

        $settings = $this->settings();
        $this->assertSame(self::KEY, $settings->apiKey?->value());
        $this->assertSame(self::LIST, $settings->listId);
        $this->assertSame('Socios', $settings->listName);
        $this->assertSame('Quiero recibir el boletín por correo.', $settings->consentText);
        $this->assertSame('https://example.com/privacidad', $settings->privacyUrl);
        $this->assertTrue($settings->lastCheck?->ok());
        $this->assertTrue($this->app->make(NewsletterAvailabilityInterface::class)->isAvailable());
    }

    public function test_saving_with_a_failing_connection_keeps_the_values_but_not_the_check(): void
    {
        Http::fake(['https://us21.api.mailchimp.com/3.0/lists*' => Http::sequence()
            ->push(['lists' => [['id' => self::LIST, 'name' => 'Socios']]], 200)
            ->push(['title' => 'API Key Invalid'], 401)]);
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::KEY])
            ->call('testConnection')
            ->fillForm(['list_id' => self::LIST, 'consent_text' => 'Acepto.'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $settings = $this->settings();
        $this->assertSame(self::LIST, $settings->listId);
        $this->assertFalse($settings->lastCheck?->ok());
        $this->assertSame(ConnectionFailure::InvalidApiKey, $settings->lastCheck->failure);
        $this->assertFalse($this->app->make(NewsletterAvailabilityInterface::class)->isAvailable());
    }

    public function test_the_stored_key_is_never_shown_and_an_empty_field_keeps_it(): void
    {
        $this->storeConfigured();
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        $component = Livewire::test(NewsletterSettingsPage::class)
            ->assertFormSet(['api_key' => null, 'server' => 'us21', 'list_id' => self::LIST])
            ->assertDontSee('fakemailchimpkey');

        $component->fillForm(['consent_text' => 'Texto nuevo.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = $this->settings();
        $this->assertSame(self::KEY, $settings->apiKey?->value());
        $this->assertSame('Texto nuevo.', $settings->consentText);
        $this->assertTrue($settings->lastCheck?->ok());
        // The check ran with the stored key
        Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Basic '.base64_encode('guildforge:'.self::KEY)]);
    }

    public function test_a_new_key_replaces_the_stored_one_and_is_checked_on_its_own_server(): void
    {
        $this->storeConfigured();
        Http::fake(['https://us6.api.mailchimp.com/3.0/lists*' => Http::response(['lists' => [['id' => self::LIST, 'name' => 'Socios']]], 200)]);
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::OTHER_KEY])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::OTHER_KEY, $this->settings()->apiKey?->value());
        $this->assertTrue($this->settings()->lastCheck?->ok());
    }

    public function test_a_key_is_required_the_first_time(): void
    {
        Http::fake();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['consent_text' => 'Acepto.'])
            ->call('save')
            ->assertHasErrors(['data.api_key']);

        $this->assertNull(DB::table('settings')->where('key', 'module_settings:newsletter')->first());
    }

    public function test_a_list_the_account_did_not_offer_is_refused(): void
    {
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::KEY])
            ->call('testConnection')
            ->fillForm(['list_id' => 'forged1234', 'consent_text' => 'Acepto.'])
            ->call('save')
            ->assertHasFormErrors(['list_id']);
    }

    public function test_the_lists_cannot_be_set_from_the_browser(): void
    {
        $this->actingAsPanelAdmin();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(NewsletterSettingsPage::class)->set('lists', ['forged1234' => 'Falsa']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeLinks(): iterable
    {
        yield 'script' => ['javascript:alert(1)'];
        yield 'protocol relative' => ['//evil.example.com/privacy'];
        yield 'data' => ['data:text/html,hi'];
        yield 'not a link' => ['privacidad'];
    }

    #[DataProvider('unsafeLinks')]
    public function test_the_privacy_link_must_be_a_web_address_or_a_path_of_the_site(string $link): void
    {
        $this->storeConfigured();
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['privacy_url' => $link])
            ->call('save')
            ->assertHasFormErrors(['privacy_url']);
    }

    public function test_nothing_reaches_mailchimp_during_an_impersonation(): void
    {
        Http::fake();
        $this->actingAsPanelAdmin();
        // "simulate" lets every panel action run (the core's safety net undoes them), so only the
        // module itself keeps Mailchimp out of it
        $this->mock(ImpersonationContextInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isActive')->andReturnTrue();
            $mock->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        });

        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::KEY])
            ->call('testConnection')
            ->assertNotified();

        Http::assertNothingSent();
    }

    public function test_saving_during_an_impersonation_never_calls_mailchimp_and_records_no_good_check(): void
    {
        Http::fake();
        $this->storeConfigured();
        $this->actingAsPanelAdmin();
        $this->mock(ImpersonationContextInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isActive')->andReturnTrue();
            $mock->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        });

        // The saved list is a valid choice, so the form passes and save() reaches the check
        Livewire::test(NewsletterSettingsPage::class)
            ->fillForm(['api_key' => self::OTHER_KEY, 'list_id' => self::LIST, 'consent_text' => 'Acepto.'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        Http::assertNothingSent();
        $settings = $this->settings();
        $this->assertSame('Acepto.', $settings->consentText);
        $this->assertSame(ConnectionFailure::Impersonation, $settings->lastCheck?->failure);
        $this->assertFalse($this->app->make(NewsletterAvailabilityInterface::class)->isAvailable());
    }

    public function test_the_check_is_dated_with_the_application_clock(): void
    {
        $this->fakeLists();
        $this->storeConfigured();
        $this->actingAsPanelAdmin();
        $this->travelTo(new DateTimeImmutable('2026-11-20 08:15:00 UTC'));

        Livewire::test(NewsletterSettingsPage::class)->call('save')->assertHasNoFormErrors();

        $this->assertSame('2026-11-20T08:15:00+00:00', $this->settings()->lastCheck?->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
    }

    public function test_the_last_check_is_shown(): void
    {
        $this->storeConfigured(new ConnectionCheck(new DateTimeImmutable('2026-11-14 09:30:00 UTC'), ConnectionFailure::Unreachable));
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Mailchimp no responde')
            ->assertSee('El boletín está oculto en la web mientras la conexión no funcione');
    }

    public function test_a_streak_of_refused_sign_ups_is_shown_from_five(): void
    {
        $this->storeConfigured();
        $this->actingAsPanelAdmin();
        $counter = $this->app->make(SubscribeFailureCounterInterface::class);

        for ($i = 0; $i < 4; $i++) {
            $counter->recordFailure();
        }
        Livewire::test(NewsletterSettingsPage::class)->assertDontSee('altas seguidas');

        $counter->recordFailure();
        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('rechazado o fallado 5 altas seguidas')
            ->assertSee('el boletín sigue visible');
    }

    public function test_a_working_connection_says_it_is_checked_every_day(): void
    {
        $this->storeConfigured(new ConnectionCheck(new DateTimeImmutable('2026-11-14 09:30:00 UTC'), null));
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Conexión correcta')
            ->assertSee('La conexión se vuelve a comprobar cada día')
            ->assertDontSee('El boletín está oculto');
    }

    public function test_nobody_waiting_to_be_deleted_shows_nothing(): void
    {
        $this->storeConfigured();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)->assertDontSee('por borrar en Mailchimp');
    }

    public function test_people_still_to_be_deleted_are_counted_and_never_named(): void
    {
        $this->storeConfigured();
        $this->waiting('ana@example.com', ConnectionFailure::InvalidApiKey);
        $this->waiting('blas@example.com');
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Quedan 2 personas por borrar en Mailchimp')
            ->assertSee('Mailchimp no acepta la clave de API')
            ->assertDontSee('ana@example.com');
    }

    public function test_trying_again_is_queued(): void
    {
        Queue::fake();
        $this->storeConfigured();
        $this->waiting('ana@example.com', ConnectionFailure::Unreachable);
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->callAction(TestAction::make('retryErasures')->schemaComponent())
            ->assertNotified();

        Queue::assertPushed(QueuedCommand::class);
    }

    public function test_counting_them_as_deleted_needs_the_box_and_says_how_many(): void
    {
        $log = Log::spy();
        $this->storeConfigured();
        $ana = $this->waiting('ana@example.com', ConnectionFailure::ListNotFound);
        $passing = $this->waiting('blas@example.com', ConnectionFailure::Unreachable);
        $this->actingAsPanelAdmin();
        $action = TestAction::make('giveUpErasures')->schemaComponent();

        $page = Livewire::test(NewsletterSettingsPage::class)
            ->mountAction($action);
        $instance = $page->instance();
        $this->assertInstanceOf(NewsletterSettingsPage::class, $instance);
        $this->assertSame('Dar por borrada a 1 persona', $instance->getMountedAction()?->getModalHeading());
        $page->fillForm(['confirmation' => false])
            ->callMountedAction()
            ->assertHasFormErrors(['confirmation']);
        $this->assertNull(PendingErasureModel::query()->findOrFail($ana)->completed_at);

        // One more needs somebody once the dialog is open: it was not among the ones counted
        $late = $this->waiting('carla@example.com', ConnectionFailure::ListNotFound);
        $page->fillForm(['confirmation' => true])->callMountedAction()->assertHasNoFormErrors();

        $this->assertNotNull(PendingErasureModel::query()->findOrFail($ana)->completed_at);
        $this->assertNull(PendingErasureModel::query()->findOrFail($ana)->subscriber_hash);
        $this->assertNull(PendingErasureModel::query()->findOrFail($passing)->completed_at);
        $this->assertNull(PendingErasureModel::query()->findOrFail($late)->completed_at);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => ($context['erasures'] ?? null) === [$ana => 'list_not_found']
            && ($context['actor_id'] ?? '') !== '')->once();
    }

    /** Only their number, the day and the list: whose they were, nobody knows any more */
    public function test_the_ones_that_can_no_longer_be_read_are_counted_apart(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        $this->storeConfigured();
        $this->waiting('ana@example.com');
        $this->changeApplicationKey(keepingTheOneBefore: false);
        $this->storeConfigured();
        $this->travel(2)->days();
        $second = $this->waiting('blas@example.com');
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Quedan 2 personas por borrar en Mailchimp')
            ->assertSee('Hay 1 persona que la web no puede borrar ahora')
            ->assertSee('Sus datos se borraron de la web el 12/12/2026. Identificador de la audiencia: '.self::LIST.'. La ayuda de esta página explica cómo buscarla. No pulses "Ya la he borrado a mano" sin haberla encontrado.')
            ->assertDontSee('Dar por borradas');

        PendingErasureModel::query()->whereKey($second)->update(['subscriber_hash' => null, 'list_id' => 'zz99yy88xx']);

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Hay 2 personas que la web no puede borrar ahora')
            ->assertSee('Sus datos se borraron de la web entre el 12/12/2026 y el 14/12/2026. Identificador de la audiencia: '.self::LIST.', zz99yy88xx. La ayuda de esta página explica cómo buscarlas. No pulses "Ya las he borrado a mano" sin haberlas encontrado a todas.');
    }

    /** Decrypting each one several times made the page slow, and an unreadable key filled the log */
    public function test_what_waits_and_the_settings_are_read_once_however_many_there_are(): void
    {
        $this->storeConfigured();
        $this->waiting('ana@example.com');
        $this->changeApplicationKey(keepingTheOneBefore: false);
        $this->app->forgetScopedInstances();
        $this->waiting('blas@example.com', ConnectionFailure::NotConfigured);
        $this->waiting('carla@example.com', ConnectionFailure::NotConfigured);
        $this->actingAsPanelAdmin();
        $log = Log::spy();
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            $reads += (int) str_contains($query->sql, 'newsletter_pending_erasures');
        });

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Hay 1 persona que la web no puede borrar ahora')
            ->assertSee('Dar por borradas');

        $this->assertSame(1, $reads);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'the saved API key cannot be read'))->once();
    }

    /** What was read before giving some up or saving is not what the page draws afterwards */
    public function test_the_page_shows_what_is_left_after_giving_some_up(): void
    {
        $this->storeConfigured();
        $this->waiting('ana@example.com', ConnectionFailure::ListNotFound);
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Queda 1 persona por borrar en Mailchimp')
            ->callAction(TestAction::make('giveUpErasures')->schemaComponent(), ['confirmation' => true])
            ->assertHasNoFormErrors()
            ->assertDontSee('por borrar en Mailchimp');
    }

    /** Whoever deleted by hand the unreadable ones must not lose the others, which are still in Mailchimp */
    public function test_each_button_counts_as_deleted_only_its_own(): void
    {
        $log = Log::spy();
        $this->storeConfigured();
        $lost = $this->waiting('ana@example.com', ConnectionFailure::InvalidApiKey);
        $this->changeApplicationKey(keepingTheOneBefore: false);
        $this->storeConfigured();
        $overdue = $this->waiting('blas@example.com', ConnectionFailure::InvalidApiKey);
        $this->actingAsPanelAdmin();
        $byHand = TestAction::make('deletedByHand')->schemaComponent('unreadable_erasures');

        $page = Livewire::test(NewsletterSettingsPage::class)->mountAction(TestAction::make('giveUpErasures')->schemaComponent());
        $this->assertSame([$overdue], $page->get('erasuresToGiveUp'));

        $page = Livewire::test(NewsletterSettingsPage::class)->mountAction($byHand);
        $instance = $page->instance();
        $this->assertInstanceOf(NewsletterSettingsPage::class, $instance);
        $this->assertSame('¿Has borrado a mano a 1 persona?', $instance->getMountedAction()?->getModalHeading());
        $page->fillForm(['confirmation' => false])->callMountedAction()->assertHasFormErrors(['confirmation']);
        $this->assertNull(PendingErasureModel::query()->findOrFail($lost)->completed_at);

        // Another one can no longer be read once the dialog is open: it was not among the ones counted
        $late = $this->waiting('carla@example.com');
        PendingErasureModel::query()->whereKey($late)->update(['subscriber_hash' => null]);
        $page->fillForm(['confirmation' => true])->callMountedAction()->assertHasNoFormErrors()->assertNotified('Se ha dado por borrada 1 persona');

        $this->assertNotNull(PendingErasureModel::query()->findOrFail($lost)->completed_at);
        $this->assertNull(PendingErasureModel::query()->findOrFail($overdue)->completed_at);
        $this->assertNotNull(PendingErasureModel::query()->findOrFail($overdue)->subscriber_hash);
        $this->assertNull(PendingErasureModel::query()->findOrFail($late)->completed_at);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => ($context['erasures'] ?? null) === [$lost => 'unreadable_record']
            && ($context['actor_id'] ?? '') !== '')->once();
    }

    public function test_which_ones_cannot_be_chosen_from_the_browser(): void
    {
        $this->storeConfigured();
        $this->actingAsPanelAdmin();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(NewsletterSettingsPage::class)->set('erasuresToGiveUp', ['another']);
    }

    public function test_a_failure_that_may_pass_offers_only_to_try_again_until_a_day_goes_by(): void
    {
        $this->storeConfigured();
        $this->waiting('ana@example.com', ConnectionFailure::Unreachable);
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertSee('Reintentar ahora')
            ->assertDontSee('Dar por borradas');

        $this->travel(25)->hours();
        Livewire::test(NewsletterSettingsPage::class)->assertSee('Dar por borradas');
    }

    public function test_choosing_another_list_says_who_is_left_out(): void
    {
        $this->storeConfigured();
        $this->fakeLists();
        $this->actingAsPanelAdmin();

        Livewire::test(NewsletterSettingsPage::class)
            ->assertDontSee('quien siga en la anterior queda fuera')
            ->call('testConnection')
            ->fillForm(['list_id' => 'zz99yy88xx'])
            ->assertSee('quien siga en la anterior queda fuera');
    }

    public function test_saving_keeps_the_form_of_the_chosen_list(): void
    {
        Http::fake(['https://us21.api.mailchimp.com/3.0/lists*' => Http::response(['lists' => [
            ['id' => self::LIST, 'name' => 'Socios', 'subscribe_url_long' => 'https://example.us21.list-manage.com/subscribe?u=1&id=2'],
            ['id' => 'zz99yy88xx', 'name' => 'Otra', 'subscribe_url_long' => 'javascript:alert(1)'],
        ]], 200)]);
        $this->storeConfigured();
        $this->actingAsPanelAdmin();

        $page = Livewire::test(NewsletterSettingsPage::class)->call('save')->assertHasNoErrors();
        $this->assertSame('https://example.us21.list-manage.com/subscribe?u=1&id=2', $this->settings()->signupUrl);

        $page->fillForm(['list_id' => 'zz99yy88xx'])->call('save')->assertHasNoErrors();
        $this->assertNull($this->settings()->signupUrl);
    }

    private function waiting(string $email, ?ConnectionFailure $failure = null): string
    {
        $id = $this->app->make(PendingErasures::class)->register(self::LIST, SubscriberHash::fromEmail($email))->id;

        if ($failure instanceof ConnectionFailure) {
            PendingErasureModel::query()->whereKey($id)->update(['last_failure' => $failure, 'attempts' => 1, 'last_attempt_at' => now()]);
        }

        return $id;
    }

    private function fakeLists(): void
    {
        Http::fake(['https://us21.api.mailchimp.com/3.0/lists*' => Http::response(['lists' => [
            ['id' => self::LIST, 'name' => 'Socios'],
            ['id' => 'zz99yy88xx', 'name' => 'Otra'],
        ]], 200)]);
    }

    private function storeConfigured(?ConnectionCheck $check = null): void
    {
        $this->app->make(NewsletterSettingsRepositoryInterface::class)->save(new NewsletterSettings(
            apiKey: MailchimpApiKey::fromString(self::KEY),
            listId: self::LIST,
            listName: 'Socios',
            consentText: 'Quiero recibir el boletín.',
            privacyUrl: '/privacidad',
            lastCheck: $check ?? new ConnectionCheck(new DateTimeImmutable, null),
        ));
    }

    private function settings(): NewsletterSettings
    {
        return $this->app->make(NewsletterSettingsRepositoryInterface::class)->get();
    }

    private function userWith(string $permissionKey): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester_'.uniqid(), 'display_name' => 'Permissions tester']);
        $permission = PermissionModel::query()->firstOrCreate(
            ['key' => $permissionKey],
            ['label' => $permissionKey, 'resource' => 'newsletter', 'action' => 'test', 'module' => 'newsletter'],
        );
        $role->permissions()->attach($permission->id);
        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
