<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\PersonalData;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Closure;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\SubscriberDataInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\ErasureOutcome;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Providers\Mailchimp\MailchimpSubscriberData;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

final class MailchimpSubscriberDataTest extends ModuleTestCase
{
    private const string EMAIL = 'Ana.Example@Example.com';

    /** 2026-06-15 12:00 UTC */
    private const int ASKED_MS = 1_781_524_800_000;

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    private FakeMailchimp $mailchimp;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailchimp = FakeMailchimp::start();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context, JSON_THROW_ON_ERROR);
        });
    }

    public function test_it_reads_everything_kept_of_a_subscriber(): void
    {
        $this->mailchimp->subscribe(self::EMAIL, [
            'merge_fields' => ['FNAME' => 'Ana', 'BIRTHDAY' => '', 7 => 'Mago', 'ADDRESS' => ['addr1' => 'Calle Mayor 1', 'addr2' => '', 'city' => 'Madrid']],
            'interests' => ['aa11' => true, 'bb22' => false, 'cc33' => true],
            'tags' => [['id' => 1, 'name' => 'Rol']],
            'tags_count' => 1,
            'marketing_permissions' => [['marketing_permission_id' => 'x', 'text' => 'Correo', 'enabled' => true]],
            'ip_signup' => '203.0.113.7',
            'timestamp_signup' => '2026-05-01T10:00:00+00:00',
            'timestamp_opt' => '',
            'location' => ['latitude' => 40.4, 'longitude' => -3.7, 'country_code' => 'ES', 'timezone' => 'Europe/Madrid'],
            'stats' => ['avg_open_rate' => 0.5, 'avg_click_rate' => 0],
            'member_rating' => 4,
            'date_added' => '2026-04-30T09:00:00+00:00',
            'email_type' => 'html',
            'consents_to_one_to_one_messaging' => false,
            'sms_subscription_last_updated' => '2026-05-02T09:00:00+00:00',
        ]);
        $this->mailchimp->collections = [
            'merge-fields' => [['tag' => 'FNAME', 'name' => 'Nombre'], ['tag' => 'ADDRESS', 'name' => 'Dirección']],
            'interest-categories' => [['id' => 'cat1', 'title' => 'Aficiones']],
            'interest-categories/cat1/interests' => [['id' => 'aa11', 'name' => 'Juegos de rol'], ['id' => 'bb22', 'name' => 'Wargames']],
            'notes' => [['id' => 9, 'note' => 'Prefiere los sábados', 'created_by' => 'Berta Gestora', 'created_at' => '2026-06-01T10:00:00+00:00']],
            'activity-feed' => [
                ['activity_type' => 'open', 'created_at_timestamp' => '2026-06-02T10:00:00+00:00', 'campaign_title' => 'Junio'],
                ['activity_type' => 'note', 'note_text' => 'Prefiere los sábados', 'created_by' => 'Berta Gestora'],
                ['activity_type' => 'conversation', 'message_text' => 'Gracias por avisar', 'is_user' => true, 'created_by' => 'Berta Gestora', 'from_email' => 'berta@example.com'],
                ['activity_type' => 'conversation', 'message_text' => '¿A qué hora es?', 'is_user' => false],
            ],
        ];

        $record = $this->data()->record(FakeMailchimp::LIST_ID, $this->ana());

        $this->assertNotNull($record);
        $this->assertSame('subscribed', $record->status);
        $this->assertSame([['label' => 'Nombre', 'value' => 'Ana'], ['label' => '7', 'value' => 'Mago'], ['label' => 'Dirección', 'value' => 'Calle Mayor 1, Madrid']], $record->fields);
        $this->assertSame(['Rol'], $record->tags);
        // One the list no longer names is said all the same
        $this->assertSame([['category' => 'Aficiones', 'name' => 'Juegos de rol'], ['category' => '', 'name' => '']], $record->groups);
        $this->assertSame([['text' => 'Correo', 'granted' => true]], $record->permissions);
        $this->assertSame('203.0.113.7', $record->facts['signup_ip']);
        $this->assertArrayNotHasKey('confirmed_at', $record->facts);
        $this->assertSame('html', $record->facts['email_type']);
        $this->assertFalse($record->facts['one_to_one']);
        $this->assertArrayHasKey('added_at', $record->facts);
        $this->assertArrayHasKey('phone_changed_at', $record->facts);
        $this->assertSame(40.4, $record->facts['latitude']);
        $this->assertSame(0.0, $record->facts['click_rate']);
        $this->assertSame(['Prefiere los sábados'], array_column($record->notes, 'text'));
        $this->assertSame(['open', 'conversation', 'conversation'], array_column($record->activity, 'type'));
        $this->assertSame([['campaign' => 'Junio'], [], ['message' => '¿A qué hora es?']], array_column($record->activity, 'details'));
        $this->assertFalse($record->activityCut);
        // Whoever wrote the note or answered is somebody else
        $this->assertStringNotContainsStringIgnoringCase('berta', serialize($record));
    }

    public function test_more_tags_than_the_member_carries_are_asked_for(): void
    {
        $this->mailchimp->subscribe(self::EMAIL, ['tags' => [['id' => 1, 'name' => 'Rol']], 'tags_count' => 2]);
        $this->mailchimp->collections['tags'] = [['id' => 1, 'name' => 'Rol'], ['id' => 2, 'name' => 'Mesa']];

        $this->assertSame(['Rol', 'Mesa'], $this->data()->record(FakeMailchimp::LIST_ID, $this->ana())?->tags);
    }

    public function test_a_very_long_activity_is_cut_and_says_so(): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        $all = MailchimpSubscriberData::ACTIVITY_PAGE * MailchimpSubscriberData::ACTIVITY_PAGES;
        $this->mailchimp->collections['activity-feed'] = array_fill(0, $all + 1, ['activity_type' => 'open']);

        $record = $this->data()->record(FakeMailchimp::LIST_ID, $this->ana());

        $this->assertCount($all, $record->activity ?? []);
        $this->assertTrue($record?->activityCut);
    }

    public function test_reading_gives_up_when_it_takes_too_long(): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        Event::listen(ResponseReceived::class, fn () => $this->travel(20)->seconds());

        $this->assertFailure(ConnectionFailure::Unreachable, fn () => $this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));
        $this->assertCount(2, $this->mailchimp->requests);
    }

    public function test_somebody_the_list_does_not_have_is_nobody_only_when_the_list_is_there(): void
    {
        $this->assertNull($this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));

        $this->assertFailure(ConnectionFailure::ListNotFound, fn () => $this->data()->record('zz99', $this->ana()));
    }

    public function test_erasing_deletes_for_good_and_not_only_archives(): void
    {
        $this->mailchimp->subscribe(self::EMAIL, ['status' => 'unsubscribed']);

        $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS);

        $this->assertFalse($this->mailchimp->has(self::EMAIL));
        $this->assertSame([FakeMailchimp::hash(self::EMAIL)], $this->mailchimp->deleted[FakeMailchimp::LIST_ID]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->body() === '{}');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
    }

    public function test_erasing_somebody_who_is_not_there_is_done_only_when_the_list_is(): void
    {
        $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS);
        $this->assertSame([], $this->mailchimp->deleted);

        $this->assertFailure(ConnectionFailure::ListNotFound, fn () => $this->data()->erase('zz99', $this->ana(), self::ASKED_MS));
    }

    /**
     * @return iterable<string, array{int, ConnectionFailure}>
     */
    public static function failures(): iterable
    {
        yield 'no answer' => [0, ConnectionFailure::Unreachable];
        yield 'too many requests' => [429, ConnectionFailure::Unreachable];
        yield 'down' => [503, ConnectionFailure::Unreachable];
        yield 'key refused' => [401, ConnectionFailure::InvalidApiKey];
        yield 'not allowed' => [405, ConnectionFailure::RequestFailed];
    }

    #[DataProvider('failures')]
    public function test_a_failure_is_never_taken_for_an_answer(int $status, ConnectionFailure $expected): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        $this->mailchimp->failure = $status;

        $this->assertFailure($expected, fn () => $this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));
        $this->assertFailure($expected, fn () => $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));
        $this->assertTrue($this->mailchimp->has(self::EMAIL));
    }

    public function test_a_deletion_mailchimp_refuses_is_a_failure(): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        $this->mailchimp->deletionFailure = 405;

        $this->assertFailure(ConnectionFailure::RequestFailed, fn () => $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function answersThatProveNothing(): iterable
    {
        yield 'any other success' => [200];
        yield 'accepted for later' => [202];
        yield 'a redirection' => [302];
    }

    #[DataProvider('answersThatProveNothing')]
    public function test_only_a_204_proves_the_deletion(int $status): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        $this->mailchimp->deletionFailure = $status;

        $this->assertFailure(ConnectionFailure::RequestFailed, fn () => $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));

        // The redirection is not followed either
        $this->assertCount(2, $this->mailchimp->requests);
    }

    public function test_a_403_with_no_json_is_a_limit_and_not_the_key(): void
    {
        $this->mailchimp->failure = 403;
        $this->assertFailure(ConnectionFailure::InvalidApiKey, fn () => $this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));

        $this->mailchimp->withoutJson = true;
        $this->assertFailure(ConnectionFailure::Unreachable, fn () => $this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));
    }

    public function test_somebody_deleted_in_between_is_deleted(): void
    {
        $this->mailchimp->subscribe(self::EMAIL);
        $this->mailchimp->goneOnDeletion = true;

        $this->assertSame(ErasureOutcome::Deleted, $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));
        $this->assertSame('GET /3.0/lists/'.FakeMailchimp::LIST_ID, end($this->mailchimp->requests));
    }

    /**
     * @return iterable<string, array{array<string, string>, ErasureOutcome}>
     */
    public static function signUps(): iterable
    {
        yield 'before' => [['timestamp_opt' => '2026-06-01T10:00:00+00:00'], ErasureOutcome::Deleted];
        yield 'on its way when it was asked for' => [['status' => 'pending', 'timestamp_signup' => '2026-06-15T12:00:30+00:00'], ErasureOutcome::Deleted];
        yield 'confirmed so close that the clocks may differ' => [['timestamp_opt' => '2026-06-15T12:00:30+00:00'], ErasureOutcome::Deleted];
        yield 'asked for later, with no confirmation' => [['timestamp_signup' => '2026-06-15T13:00:00+00:00'], ErasureOutcome::Deleted];
        yield 'later, not confirmed yet' => [['status' => 'pending', 'timestamp_signup' => '2026-06-15T13:00:00+00:00'], ErasureOutcome::Deleted];
        yield 'confirmed later' => [['timestamp_signup' => '2026-06-01T10:00:00+00:00', 'timestamp_opt' => '2026-06-16T10:00:00+00:00'], ErasureOutcome::SignedUpAgain];
        yield 'later, and left since' => [['status' => 'unsubscribed', 'timestamp_opt' => '2026-06-16T10:00:00+00:00'], ErasureOutcome::Deleted];
        yield 'no date' => [['timestamp_opt' => ''], ErasureOutcome::Deleted];
    }

    /**
     * @param  array<string, string>  $member
     */
    #[DataProvider('signUps')]
    public function test_a_consent_given_after_asking_to_be_erased_stays(array $member, ErasureOutcome $expected): void
    {
        $this->mailchimp->subscribe(self::EMAIL, $member);

        $this->assertSame($expected, $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));
        $this->assertSame($expected === ErasureOutcome::SignedUpAgain, $this->mailchimp->has(self::EMAIL));
    }

    public function test_nothing_is_sent_while_impersonating(): void
    {
        $this->mock(ImpersonationContextInterface::class)->shouldReceive('isActive')->andReturnTrue();

        $this->assertFailure(ConnectionFailure::Impersonation, fn () => $this->data()->record(FakeMailchimp::LIST_ID, $this->ana()));
        $this->assertFailure(ConnectionFailure::Impersonation, fn () => $this->data()->erase(FakeMailchimp::LIST_ID, $this->ana(), self::ASKED_MS));
        $this->assertSame([], $this->mailchimp->requests);
    }

    private function data(): SubscriberDataInterface
    {
        return $this->app->make(NewsletterProviderFactoryInterface::class)
            ->subscriberData(MailchimpApiKey::fromString('fakemailchimpkeyfakemailchimpkey-us21'));
    }

    private function ana(): SubscriberHash
    {
        return SubscriberHash::fromEmail(self::EMAIL);
    }

    private function assertFailure(ConnectionFailure $expected, Closure $call): void
    {
        try {
            $call();
            $this->fail('A NewsletterProviderException was expected');
        } catch (NewsletterProviderException $exception) {
            $this->assertSame($expected, $exception->failure);
            $this->assertNull($exception->getPrevious());
        }

        $said = $exception->getMessage().implode("\n", $this->logged);
        $this->assertStringNotContainsStringIgnoringCase(self::EMAIL, $said);
        $this->assertStringNotContainsString(FakeMailchimp::hash(self::EMAIL), $said);
        $this->assertStringNotContainsString('fakemailchimpkey', $said);
    }
}
