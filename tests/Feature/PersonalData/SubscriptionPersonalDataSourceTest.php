<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Modules\Newsletter\Console\Commands\FinishErasuresCommand;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\Exceptions\NewsletterSettingsUnreadableException;
use Modules\Newsletter\Infrastructure\Jobs\FinishPendingErasureJob;
use Modules\Newsletter\Infrastructure\PersonalData\SubscriptionPersonalDataSource;
use Modules\Newsletter\Infrastructure\Services\ProfileNewsletterService;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
use RuntimeException;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

/**
 * The data is in Mailchimp, not in a table of the module: the two common tests that look for it in
 * the tables are written again here against an account that remembers (FakeMailchimp). The rest are
 * the contract's own.
 */
final class SubscriptionPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use ConfiguresNewsletter;

    protected ?string $moduleName = 'newsletter';

    private FakeMailchimp $mailchimp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(Kernel::class)->registerCommand($this->app->make(FinishErasuresCommand::class));
        $this->mailchimp = FakeMailchimp::start();
        $this->configureNewsletter();
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(SubscriptionPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->mailchimp->subscribe($person->email, ['merge_fields' => ['FNAME' => $person->firstName, 'PHONE' => $person->phone]]);
    }

    protected function personalDataTables(): array
    {
        return ['newsletter_pending_erasures'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    public function test_personal_data_erasure_leaves_nothing_that_names_the_person(): void
    {
        $person = PersonalDataPerson::make();

        $this->assertErasedFromMailchimp($this->personalDataAccountSubject($person), $person);
    }

    public function test_personal_data_of_an_email_without_account_is_exported_and_erased(): void
    {
        $person = PersonalDataPerson::make();

        $this->assertErasedFromMailchimp(PersonalDataSubject::forEmail($person->email), $person);
    }

    public function test_the_copy_reads_as_words(): void
    {
        $this->mailchimp->subscribe('ana@example.com', [
            'status' => 'unsubscribed',
            'merge_fields' => ['FNAME' => 'Ana', 'MMERGE7' => 'Sí', 'OLD' => 'x', 'OLDER' => 'y'],
            'language' => 'es',
            'location' => ['country_code' => 'ES'],
            'stats' => ['avg_open_rate' => 0.255],
            'timestamp_signup' => '2026-07-01T10:00:00+00:00',
            'interests' => ['aa11' => true],
            'marketing_permissions' => [['text' => 'Correo', 'enabled' => false]],
        ]);
        $this->mailchimp->collections = [
            'merge-fields' => [['tag' => 'FNAME', 'name' => 'Nombre'], ['tag' => 'MMERGE7', 'name' => '2026'], ['tag' => 'OLD', 'name' => 'Repetido'], ['tag' => 'OLDER', 'name' => 'Repetido']],
            'activity-feed' => [
                ['activity_type' => 'click', 'created_at_timestamp' => '2026-07-02T10:00:00+00:00', 'campaign_title' => 'Julio', 'link_clicked' => 'https://example.com'],
                ['activity_type' => 'brand_new_thing'],
            ],
        ];

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('ana@example.com'));

        $this->assertSame('unsubscribed', $export->data['status']);
        $this->assertStringStartsWith('2026-07-01T', $export->data['signup_at']);
        $this->assertSame(
            ['Suscripción al boletín', 'Datos de la suscripción', 'Etiquetas y grupos', 'Permisos de contacto', 'Clic en un correo', 'Otra actividad: brand new thing'],
            array_column($export->records, 'title'),
        );
        $subscription = $export->records[0]->fields;
        $this->assertSame('De baja', $subscription['Estado']);
        $this->assertSame('español', $subscription['Idioma']);
        $this->assertSame('España', $subscription['País aproximado']);
        $this->assertSame('25.5 %', $subscription['Correos abiertos']);
        $this->assertSame(['Nombre' => 'Ana', 'Campo 2026' => 'Sí', 'Repetido' => 'x', 'Repetido (2)' => 'y'], $export->records[1]->fields);
        $this->assertSame(['Grupos' => 'Un grupo sin nombre'], $export->records[2]->fields);
        $this->assertSame('Julio', $export->records[4]->fields['Correo']);
        // A key of ours never reaches the reader
        $this->assertStringNotContainsString('personal_data.', (string) json_encode($export->records));
    }

    public function test_every_activity_mailchimp_documents_has_a_name(): void
    {
        $types = ['bounce', 'click', 'conversation', 'ecommerce_signup', 'event', 'web_engagement', 'generic_signup', 'landing_page_signup',
            'marketing_permission', 'open', 'order', 'postcard_sent', 'sent', 'signup', 'squatter_signup', 'unsub', 'website_signup',
            'survey_response', 'sms_bulk_sent', 'inbox_thread', 'qbo_payment_link', 'video_call_transcripts', 'whatsapp_bulk_sent', 'whatsapp_delivered'];

        foreach (['es', 'en'] as $locale) {
            foreach ($types as $type) {
                $this->assertTrue(Lang::hasForLocale("newsletter::personal_data.activities.{$type}", $locale), "{$type} ({$locale})");
            }
        }
    }

    public function test_an_account_with_no_verified_address_has_no_subscription_here(): void
    {
        $this->mailchimp->subscribe('ana@example.com');
        $user = UserModel::factory()->create(['email' => 'ana@example.com', 'email_verified_at' => null]);
        $subject = PersonalDataSubject::forAccount((string) $user->id);

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($subject)->outcome);
        $this->assertTrue($this->mailchimp->has('ana@example.com'));
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_never_configured_there_is_nothing_and_nothing_stops(): void
    {
        DB::table('settings')->where('key', 'module_settings:newsletter')->delete();
        $subject = PersonalDataSubject::forEmail('ana@example.com');

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->erase($subject);
        $this->assertDatabaseCount('newsletter_pending_erasures', 0);
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_a_key_that_cannot_be_read_is_never_taken_for_no_key(): void
    {
        $this->storeSettings(['api_key' => 'not encrypted with this key', 'list_id' => self::LIST_ID]);
        $subject = PersonalDataSubject::forEmail('ana@example.com');

        foreach (['exportFor', 'eraseFor'] as $method) {
            try {
                $this->personalDataSource()->{$method}($subject);
                $this->fail("{$method} answered without knowing");
            } catch (NewsletterSettingsUnreadableException $exception) {
                $this->assertStringNotContainsString('not encrypted', $exception->getMessage());
            }
        }

        $this->assertFalse($this->app->make(PersonalDataReaderInterface::class)->eraseFor($subject)->isRead());
    }

    public function test_a_copy_fails_when_mailchimp_does_not_answer(): void
    {
        $this->mailchimp->failure = 503;
        $subject = PersonalDataSubject::forEmail('ana@example.com');

        $this->assertFalse($this->app->make(PersonalDataReaderInterface::class)->exportFrom('newsletter.subscription', $subject)->isRead());
        $this->expectException(NewsletterProviderException::class);
        $this->personalDataSource()->exportFor($subject);
    }

    public function test_mailchimp_down_does_not_keep_the_account_and_the_deletion_waits(): void
    {
        $this->mailchimp->subscribe('ana@example.com');
        $this->mailchimp->failure = 503;
        $user = UserModel::factory()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertNotNull(UserModel::query()->withTrashed()->findOrFail($user->id)->anonymized_at);
        $this->assertDatabaseHas('newsletter_pending_erasures', ['completed_at' => null, 'last_failure' => 'unreachable']);

        $this->mailchimp->failure = null;
        $this->assertSame(0, Artisan::call('newsletter:finish-erasures'));

        $this->assertFalse($this->mailchimp->has('ana@example.com'));
    }

    public function test_nothing_is_asked_nor_kept_when_the_erasure_is_undone(): void
    {
        $this->mailchimp->subscribe('ana@example.com');

        try {
            DB::transaction(function (): never {
                $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.com'));

                throw new RuntimeException('a later source fails');
            });
        } catch (RuntimeException) {
        }

        $this->assertDatabaseCount('newsletter_pending_erasures', 0);
        $this->assertSame([], $this->mailchimp->requests);
        $this->assertTrue($this->mailchimp->has('ana@example.com'));
    }

    public function test_what_waits_never_holds_the_address_nor_its_plain_hash(): void
    {
        Queue::fake([FinishPendingErasureJob::class]);

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

        $row = serialize(DB::table('newsletter_pending_erasures')->first());
        $this->assertStringNotContainsString('ana@example', $row);
        $this->assertStringNotContainsString(FakeMailchimp::hash('ana@example.com'), $row);
        Queue::assertPushed(FinishPendingErasureJob::class, function (FinishPendingErasureJob $job): bool {
            $queued = serialize($job);

            return ! str_contains($queued, 'ana') && ! str_contains($queued, FakeMailchimp::hash('ana@example.com'));
        });
    }

    public function test_what_the_profile_remembered_is_forgotten(): void
    {
        $keys = [ProfileNewsletterService::key('user-1', 'ana@example.com'), ProfileNewsletterService::joinedAgainKey('ana@example.com')];
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $keys[0] = ProfileNewsletterService::key((string) $user->id, 'ana@example.com');
        foreach ($keys as $key) {
            Cache::put($key, 'x', 60);
        }

        $this->erase(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.com'));

        foreach ($keys as $key) {
            $this->assertFalse(Cache::has($key));
        }
    }

    private function assertErasedFromMailchimp(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $other = PersonalDataPerson::make();
        $this->seedPersonalData($subject, $person);
        $this->seedPersonalData(PersonalDataSubject::forEmail($other->email), $other);
        $this->assertFalse($this->personalDataSource()->exportFor($subject)->isEmpty());

        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($subject)->outcome);

        $this->assertFalse($this->mailchimp->has($person->email));
        $this->assertSame([FakeMailchimp::hash($person->email)], $this->mailchimp->deleted[self::LIST_ID]);
        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->assertTrue($this->mailchimp->has($other->email), "Another person's subscription must stay.");
        $this->assertDatabaseHas('newsletter_pending_erasures', ['subscriber_hash' => null, 'last_failure' => null]);
        $this->assertDatabaseMissing('newsletter_pending_erasures', ['completed_at' => null]);
    }

    private function erase(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function storeSettings(array $settings): void
    {
        DB::table('settings')->where('key', 'module_settings:newsletter')->update(['value' => json_encode($settings, JSON_THROW_ON_ERROR)]);
    }
}
