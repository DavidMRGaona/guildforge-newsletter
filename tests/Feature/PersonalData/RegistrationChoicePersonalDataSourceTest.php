<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Http;
use Modules\Newsletter\Infrastructure\PersonalData\RegistrationChoicePersonalDataSource;
use Modules\Newsletter\Infrastructure\Registration\RegistrationChoices;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class RegistrationChoicePersonalDataSourceTest extends PersonalDataSourceTestCase
{
    protected ?string $moduleName = 'newsletter';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(RegistrationChoicePersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->app->make(RegistrationChoices::class)->remember((string) $subject->userId(), now()->getTimestampMs());
    }

    protected function personalDataTables(): array
    {
        return ['newsletter_registration_choices'];
    }

    public function test_an_account_with_no_verified_address_gets_its_choice_in_the_copy(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $user = UserModel::factory()->unverified()->create();
        $subject = PersonalDataSubject::forAccount($user->id);
        $this->app->make(RegistrationChoices::class)->remember($user->id, now()->getTimestampMs());

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringStartsWith('2026-12-23T', $export->data['asked_at']);
        $this->assertSame('Boletín pedido al registrarse', $export->records[0]->title);
        $this->assertSame(['Casilla marcada'], array_keys($export->records[0]->fields));
        $this->assertStringNotContainsString('personal_data.', (string) json_encode($export->records));
    }
}
