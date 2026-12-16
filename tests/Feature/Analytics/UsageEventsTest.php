<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Analytics;

use App\Domain\Events\RegistrationFieldsSubmitted;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Infrastructure\Registration\SubscribeAfterRegistration;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnRegistrationField;
use Modules\Newsletter\NewsletterServiceProvider;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Analytics\FakeUsagePublisher;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Modules\ModuleTestCase;

final class UsageEventsTest extends ModuleTestCase
{
    use ConfiguresNewsletter;
    use InteractsWithUsageEvents;

    private const string REQUESTED = 'newsletter.subscription.requested';

    private const string CANCELLED = 'newsletter.subscription.cancelled';

    private const string EMAIL = 'ana@example.com';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    private FakeUsagePublisher $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        Cache::flush();
        $this->configureNewsletter();
        $this->usage = $this->fakeUsageEvents();
    }

    protected function tearDown(): void
    {
        $this->usage->assertNothingUndeclared();

        parent::tearDown();
    }

    public function test_the_declarations_are_valid(): void
    {
        $this->assertUsageEventsAreValid(new NewsletterServiceProvider($this->app));
    }

    public function test_only_the_two_events_are_declared(): void
    {
        $names = array_map(
            static fn ($definition): string => $definition->name,
            (new NewsletterServiceProvider($this->app))->registerUsageEvents(),
        );

        $this->assertSame([self::REQUESTED, self::CANCELLED], $names);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webPlacements(): array
    {
        return [
            'footer' => ['footer'],
            'popup' => ['popup'],
            'link page' => ['link_page'],
            'page' => ['page'],
        ];
    }

    #[DataProvider('webPlacements')]
    public function test_the_web_form_records_the_placement_it_was_sent_from(string $placement): void
    {
        $this->postJson('/newsletter', $this->form(['placement' => $placement]))->assertOk();

        $this->usage->assertRecorded(self::REQUESTED, ['placement' => $placement]);
    }

    public function test_a_missing_placement_is_other(): void
    {
        $this->postJson('/newsletter', $this->form())->assertOk();

        $this->usage->assertRecorded(self::REQUESTED, ['placement' => 'other']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unknownPlacements(): array
    {
        return [
            'a word nobody offers' => ['sidebar'],
            'one the server records itself' => ['registration'],
            'text' => ['https://spam.example/?a=ana@example.com'],
            'a list' => [['footer']],
        ];
    }

    #[DataProvider('unknownPlacements')]
    public function test_an_unknown_placement_is_other_and_the_subscription_goes_on(mixed $placement): void
    {
        $this->postJson('/newsletter', $this->form(['placement' => $placement]))->assertOk();

        $this->usage->assertRecorded(self::REQUESTED, ['placement' => 'other']);
    }

    public function test_an_unknown_placement_is_never_the_reason_for_a_validation_error(): void
    {
        $this->postJson('/newsletter', $this->form(['placement' => 'sidebar', 'consent' => false]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['consent'])
            ->assertJsonMissingValidationErrors(['placement']);

        $this->usage->assertNothingRecorded();
    }

    public function test_the_honeypot_records_nothing(): void
    {
        $this->postJson('/newsletter', $this->form(['website' => 'https://spam.example', 'placement' => 'footer']))->assertOk();

        $this->usage->assertNothingRecorded();
    }

    public function test_an_invalid_form_records_nothing(): void
    {
        $this->postJson('/newsletter', $this->form(['email' => 'not-an-address', 'placement' => 'footer']))->assertUnprocessable();

        $this->usage->assertNothingRecorded();
    }

    public function test_the_event_never_carries_the_address_or_the_name(): void
    {
        $this->postJson('/newsletter', $this->form(['placement' => 'popup']))->assertOk();

        $recorded = json_encode($this->usage->recorded(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('ana@example.com', $recorded);
        $this->assertStringNotContainsString('Ana', $recorded);
    }

    public function test_subscribing_from_the_profile_records_the_profile_placement(): void
    {
        $user = UserModel::factory()->create(['email' => self::EMAIL]);
        $this->fakeMember('unsubscribed');

        $this->actingAs($user)->postJson('/perfil/boletin')->assertOk();

        $this->usage->assertRecorded(self::REQUESTED, ['placement' => 'profile']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusesThatCannotSubscribe(): array
    {
        return [
            'subscribed' => ['subscribed'],
            'pending' => ['pending'],
            'bounced' => ['cleaned'],
        ];
    }

    #[DataProvider('statusesThatCannotSubscribe')]
    public function test_a_repeated_profile_subscription_records_nothing(string $mailchimp): void
    {
        $user = UserModel::factory()->create(['email' => self::EMAIL]);
        $this->fakeMember($mailchimp);

        $this->actingAs($user)->postJson('/perfil/boletin')->assertOk();

        $this->usage->assertNothingRecorded();
    }

    public function test_unsubscribing_from_the_profile_records_the_cancellation_without_properties(): void
    {
        $user = UserModel::factory()->create(['email' => self::EMAIL]);
        $this->fakeMember('subscribed');

        $this->actingAs($user)->deleteJson('/perfil/boletin')->assertOk();

        $this->usage->assertRecorded(self::CANCELLED, []);
    }

    public function test_a_repeated_profile_unsubscription_records_nothing(): void
    {
        $user = UserModel::factory()->create(['email' => self::EMAIL]);
        $this->fakeMember('unsubscribed');

        $this->actingAs($user)->deleteJson('/perfil/boletin')->assertOk();

        $this->usage->assertNothingRecorded();
    }

    public function test_the_registration_checkbox_records_the_registration_placement(): void
    {
        $user = UserModel::factory()->create(['email' => self::EMAIL]);

        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($user->id, [SubscribeOnRegistrationField::KEY => true]));

        $this->usage->assertRecorded(self::REQUESTED, ['placement' => 'registration']);
    }

    public function test_the_registration_records_nothing_when_nothing_was_requested(): void
    {
        $user = UserModel::factory()->create();
        $handler = $this->app->make(SubscribeAfterRegistration::class);

        $handler->handle(new RegistrationFieldsSubmitted($user->id, [SubscribeOnRegistrationField::KEY => false]));
        $handler->handle(new RegistrationFieldsSubmitted('00000000-0000-7000-8000-000000000000', [SubscribeOnRegistrationField::KEY => true]));
        $this->configureNewsletter(lastCheckOk: false);
        $this->app->forgetInstance(NewsletterAvailabilityInterface::class);
        $handler->handle(new RegistrationFieldsSubmitted($user->id, [SubscribeOnRegistrationField::KEY => true]));

        $this->usage->assertNothingRecorded();
    }

    private function fakeMember(string $status): void
    {
        Http::fake([$this->memberUrl(self::EMAIL) => Http::response(['status' => $status], 200)]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return [...['email' => self::EMAIL, 'name' => 'Ana', 'consent' => true, 'website' => ''], ...$changes];
    }
}
