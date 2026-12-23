<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Registration;

use App\Application\Registration\Services\RegistrationFieldRegistryInterface;
use App\Domain\Events\RegistrationFieldsSubmitted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnRegistrationField;
use Modules\Newsletter\NewsletterServiceProvider;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Tests\Support\Modules\ModuleTestCase;

final class RegistrationFieldTest extends ModuleTestCase
{
    use ConfiguresNewsletter;

    private const string KEY = 'newsletter.subscribe';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->configureNewsletter();
    }

    public function test_the_provider_offers_the_field(): void
    {
        $provider = new NewsletterServiceProvider($this->app);

        $this->assertSame([SubscribeOnRegistrationField::class], $provider->registerRegistrationFields());
    }

    public function test_the_field_is_an_unticked_checkbox_with_its_texts(): void
    {
        $field = $this->app->make(SubscribeOnRegistrationField::class);

        $this->assertSame(self::KEY, $field->key());
        $this->assertSame('Quiero recibir el boletín', $field->label());
        $this->assertNotEmpty($field->description());
        $this->assertSame([], $field->rules());
    }

    public function test_the_field_is_available_only_while_the_newsletter_is_available(): void
    {
        $this->assertTrue($this->app->make(SubscribeOnRegistrationField::class)->isAvailable());

        $this->configureNewsletter(lastCheckOk: false);
        $this->app->forgetInstance(NewsletterAvailabilityInterface::class);

        $this->assertFalse($this->app->make(SubscribeOnRegistrationField::class)->isAvailable());
    }

    public function test_the_registration_page_draws_the_field_only_while_the_newsletter_is_available(): void
    {
        $this->get('/registro')->assertOk()->assertInertia(fn ($page) => $page
            ->where('registrationFields.0.key', self::KEY));

        $this->configureNewsletter(lastCheckOk: false);

        $this->get('/registro')->assertOk()->assertInertia(fn ($page) => $page
            ->where('registrationFields', []));
    }

    public function test_ticking_the_box_dispatches_the_event_with_the_choice(): void
    {
        $this->app->make(RegistrationFieldRegistryInterface::class)->register(SubscribeOnRegistrationField::class, 'newsletter');
        Event::fake([RegistrationFieldsSubmitted::class]);

        $this->post('/registro', $this->form(true))->assertRedirect();

        Event::assertDispatched(RegistrationFieldsSubmitted::class, fn (RegistrationFieldsSubmitted $event): bool => $event->ticked(self::KEY));
    }

    /**
     * @return array<string, mixed>
     */
    private function form(bool $ticked): array
    {
        return [
            'name' => 'Persona de ejemplo',
            'display_name' => 'Ejemplo',
            'email' => 'persona@example.com',
            'password' => 'secret-password-123',
            'password_confirmation' => 'secret-password-123',
            'registration_fields' => [self::KEY => $ticked],
        ];
    }
}
