<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Erasure;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Console\Commands\FinishErasuresCommand;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureNotices;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\CheckErasedSubscriberJob;
use Modules\Newsletter\Infrastructure\Jobs\FinishPendingErasureJob;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\PersonalData\SubscriptionPersonalDataSource;
use Modules\Newsletter\Infrastructure\Support\SubscriberLock;
use Modules\Newsletter\Notifications\ErasuresWaitingNotification;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Support\Modules\ModuleTestCase;

final class PendingErasuresTest extends ModuleTestCase
{
    use ConfiguresNewsletter;

    private const string ANA = 'ana@example.com';

    private const string BLAS = 'blas@example.com';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    private FakeMailchimp $mailchimp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(new DateTimeImmutable('2026-12-23 10:00:00'));
        Notification::fake();
        $this->app->make(Kernel::class)->registerCommand($this->app->make(FinishErasuresCommand::class));
        $this->mailchimp = FakeMailchimp::start();
        $this->configureNewsletter();
        $this->mailchimp->subscribe(self::ANA);
        $this->mailchimp->subscribe(self::BLAS);
    }

    public function test_it_runs_every_hour(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'newsletter:finish-erasures'));

        $this->assertCount(1, $events);
        $this->assertSame('20 * * * *', $events->first()?->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }

    public function test_one_asked_for_twice_changes_nothing(): void
    {
        $first = $this->register(self::ANA);
        $before = $this->stored();

        $this->travel(1)->hours();
        $this->assertSame($first, $this->register(' ANA@example.com '));

        $this->assertSame($before, $this->stored());
    }

    public function test_one_done_asked_for_again_changes_nothing(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);
        $before = $this->stored();

        $this->travel(1)->days();
        $this->eraseAsTheCoreDoes(self::ANA);

        $this->assertSame($before, $this->stored());
    }

    public function test_nothing_is_written_in_the_transaction_for_one_already_done(): void
    {
        Queue::fake([CheckErasedSubscriberJob::class]);
        $this->processor()->finish($this->register(self::ANA));
        $before = $this->stored();
        $this->mailchimp->subscribe(self::ANA);
        $this->travel(2)->hours();

        $this->eraseAsTheCoreDoes(self::ANA);

        $this->assertSame($before, $this->stored());
        $this->assertContains(ShouldBeEncrypted::class, class_implements(CheckErasedSubscriberJob::class));
        Queue::assertPushed(CheckErasedSubscriberJob::class, static fn (CheckErasedSubscriberJob $job): bool => ! str_contains(serialize($job), 'ana@'));
    }

    public function test_a_sign_up_on_the_site_since_then_is_erased_too(): void
    {
        // Still waiting: the sign-up in the queue is dropped
        $id = $this->register(self::ANA);
        $this->travel(1)->hours();
        $job = $this->askToJoin(self::ANA);
        $this->travel(1)->hours();
        $this->register(self::ANA);
        $this->subscribe($job);
        $this->assertNull($this->row($id)->completed_at);
        $this->assertSame([], $this->mailchimp->requests);

        // Done: opened again in the transaction
        $this->processor()->finish($id);
        $this->travel(1)->hours();
        $job = $this->askToJoin(self::ANA);
        $this->travel(1)->hours();
        $this->assertSame($id, $this->register(self::ANA));
        $this->assertNull($this->row($id)->completed_at);
        $this->assertNotNull($this->row($id)->subscriber_hash);
        $this->subscribe($job);
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    public function test_somebody_who_came_back_can_be_erased_again(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);
        $this->assertNull(DB::table('newsletter_pending_erasures')->value('subscriber_hash'));

        // Through Mailchimp's own form
        $this->travel(2)->hours();
        $this->mailchimp->subscribe(self::ANA);
        $this->travel(2)->hours();
        $this->eraseAsTheCoreDoes(self::ANA);

        $this->assertFalse($this->mailchimp->has(self::ANA));
        $this->assertNotNull($this->row($id)->completed_at);
    }

    public function test_while_mailchimp_does_not_say_whether_they_came_back_it_waits_again(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);
        $this->mailchimp->subscribe(self::ANA);
        $this->mailchimp->failure = 503;
        $this->travel(1)->hours();
        $job = $this->check();

        $job->handle($this->processor(), $this->app->make(PendingErasures::class));
        $job->assertReleased(30);
        $this->assertNotNull($this->row($id)->completed_at);

        $this->assertInstanceOf(FakeJob::class, $job->job);
        $job->job->attempts = 4;
        $job->handle($this->processor(), $this->app->make(PendingErasures::class));
        $this->assertNull($this->row($id)->completed_at);

        $this->mailchimp->failure = null;
        Artisan::call('newsletter:finish-erasures');
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    public function test_one_forgotten_while_it_is_written_down_is_written_again(): void
    {
        $this->processor()->finish($this->register(self::ANA));
        $deleted = false;
        DB::listen(static function (QueryExecuted $query) use (&$deleted): void {
            // Right after the insert that found the old row, the cleaning takes it away
            if (! $deleted && str_contains($query->sql, 'insert') && str_contains($query->sql, 'newsletter_pending_erasures')) {
                $deleted = true;
                DB::table('newsletter_pending_erasures')->delete();
            }
        });

        $id = $this->register(self::ANA);

        $this->assertTrue($deleted);
        $this->assertNull($this->row($id)->completed_at);
    }

    /** Nothing proves who signed up there: anybody can write somebody else's address in that form */
    public function test_a_stuck_erasure_is_done_though_the_person_came_back_through_their_form(): void
    {
        $id = $this->register(self::ANA);
        $this->mailchimp->failure = 503;
        $this->processor()->finish($id);

        $this->travel(3)->hours();
        $this->mailchimp->failure = null;
        $this->mailchimp->subscribe(self::ANA, ['timestamp_opt' => now()->toIso8601String()]);

        $this->assertNull($this->processor()->finish($id));
        $this->assertNotNull($this->row($id)->completed_at);
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    /**
     * @return iterable<string, array{int|null, int}>
     */
    public static function answersToTheCheck(): iterable
    {
        yield 'Mailchimp says they are back' => [null, 1];
        yield 'Mailchimp never answers' => [503, 4];
    }

    #[DataProvider('answersToTheCheck')]
    public function test_one_forgotten_before_it_was_checked_is_written_down_again(?int $failure, int $attempts): void
    {
        $this->processor()->finish($this->register(self::ANA));
        $this->travel(PendingErasures::DAYS_KEPT_ONCE_DONE)->days();
        $this->mailchimp->subscribe(self::ANA);
        $askedMs = now()->getTimestampMs();
        $job = $this->check($attempts);
        $this->travel(1)->hours();
        $this->app->make(PendingErasures::class)->forgetDone();
        $this->assertSame([], $this->stored());

        $this->mailchimp->failure = $failure;
        $job->handle($this->processor(), $this->app->make(PendingErasures::class));

        $this->assertSame($askedMs, PendingErasureModel::query()->sole()->asked_ms);
        $this->mailchimp->failure = null;
        Artisan::call('newsletter:finish-erasures');
        $this->assertFalse($this->mailchimp->has(self::ANA));
        $this->assertNotNull(PendingErasureModel::query()->sole()->completed_at);
    }

    public function test_nothing_is_written_down_again_when_nobody_came_back(): void
    {
        $this->mailchimp->lists = [self::LIST_ID => []];

        $this->check()->handle($this->processor(), $this->app->make(PendingErasures::class));

        $this->assertSame([], $this->stored());
    }

    public function test_a_failure_keeps_it_waiting_with_the_reason(): void
    {
        $id = $this->register(self::ANA);
        $this->mailchimp->failure = 401;

        $this->assertSame(ConnectionFailure::InvalidApiKey, $this->processor()->finish($id));

        $row = $this->row($id);
        $this->assertNull($row->completed_at);
        $this->assertSame(1, $row->attempts);
        $this->assertSame(ConnectionFailure::InvalidApiKey, $row->last_failure);
        $this->assertNotNull($row->subscriber_hash);
    }

    public function test_a_list_of_another_account_is_never_taken_for_done(): void
    {
        $id = $this->register(self::ANA);
        // The key saved now is another account's: its answer about the member is the same 404
        $this->mailchimp->lists = ['other1' => []];

        $this->assertSame(ConnectionFailure::ListNotFound, $this->processor()->finish($id));
        $this->assertNull($this->row($id)->completed_at);
    }

    public function test_one_that_cannot_be_decrypted_waits_for_somebody(): void
    {
        $id = $this->register(self::ANA);
        DB::table('newsletter_pending_erasures')->update(['subscriber_hash' => 'another key']);

        $this->assertSame(ConnectionFailure::UnreadableRecord, $this->processor()->finish($id));
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_without_settings_it_waits(): void
    {
        $id = $this->register(self::ANA);
        DB::table('settings')->where('key', 'module_settings:newsletter')->delete();

        $this->assertSame(ConnectionFailure::NotConfigured, $this->processor()->finish($id));
    }

    public function test_the_run_goes_through_all_of_them(): void
    {
        $this->register(self::ANA);
        $this->register(self::BLAS);

        $this->assertSame(0, Artisan::call('newsletter:finish-erasures'));

        $this->assertFalse($this->mailchimp->has(self::ANA));
        $this->assertFalse($this->mailchimp->has(self::BLAS));
    }

    public function test_the_run_stops_when_the_rest_would_fail_the_same(): void
    {
        $this->register(self::ANA);
        $this->register(self::BLAS);
        $this->mailchimp->failure = 503;

        $this->assertSame(1, Artisan::call('newsletter:finish-erasures'));

        $this->assertCount(1, $this->mailchimp->requests);
    }

    public function test_one_mailchimp_refuses_does_not_stop_the_others(): void
    {
        $stuck = $this->register(self::ANA);
        $other = $this->register(self::BLAS);
        DB::table('newsletter_pending_erasures')->where('id', $stuck)->update(['subscriber_hash' => 'broken']);

        $this->assertSame(1, Artisan::call('newsletter:finish-erasures'));

        $this->assertNull($this->row($stuck)->completed_at);
        $this->assertNotNull($this->row($other)->completed_at);
    }

    public function test_with_nothing_waiting_mailchimp_is_not_asked(): void
    {
        $this->assertSame(0, Artisan::call('newsletter:finish-erasures'));

        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_one_done_is_forgotten_after_a_month(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);

        $this->travel(29)->days();
        Artisan::call('newsletter:finish-erasures');
        $this->assertDatabaseCount('newsletter_pending_erasures', 1);

        $this->travel(2)->days();
        Artisan::call('newsletter:finish-erasures');
        $this->assertDatabaseCount('newsletter_pending_erasures', 0);
    }

    public function test_nothing_happens_while_impersonating(): void
    {
        $id = $this->register(self::ANA);
        $this->mock(ImpersonationContextInterface::class)->shouldReceive('isActive')->andReturnTrue();

        $this->assertSame(ConnectionFailure::Impersonation, $this->processor()->finish($id));
        $this->assertSame(0, $this->row($id)->attempts);
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_the_job_waits_and_tries_again_what_may_pass(): void
    {
        $this->mailchimp->failure = 503;
        $job = (new FinishPendingErasureJob($this->register(self::ANA)))->withFakeQueueInteractions();

        $job->handle($this->processor(), $this->notices());

        $job->assertReleased(30);
    }

    public function test_the_job_leaves_to_somebody_what_will_not_pass(): void
    {
        $holder = $this->holder();
        $this->mailchimp->failure = 401;
        $job = (new FinishPendingErasureJob($this->register(self::ANA)))->withFakeQueueInteractions();

        $job->handle($this->processor(), $this->notices());

        $job->assertNotReleased();
        $job->assertNotFailed();
        Notification::assertSentTo($holder, ErasuresWaitingNotification::class, static fn (ErasuresWaitingNotification $notice): bool => $notice->waiting === 1
            && $notice->failure === ConnectionFailure::InvalidApiKey);
    }

    public function test_a_provider_that_is_down_is_told_after_a_day_and_then_every_week(): void
    {
        $holder = $this->holder();
        $this->register(self::ANA);
        $this->mailchimp->failure = 503;

        Artisan::call('newsletter:finish-erasures');
        Notification::assertNothingSent();

        $this->travel(25)->hours();
        Artisan::call('newsletter:finish-erasures');
        Artisan::call('newsletter:finish-erasures');
        Notification::assertSentToTimes($holder, ErasuresWaitingNotification::class, 1);

        // One more does not bring another notice within the week
        $this->register(self::BLAS);
        $this->travel(2)->days();
        Artisan::call('newsletter:finish-erasures');
        Notification::assertSentToTimes($holder, ErasuresWaitingNotification::class, 1);

        $this->travel(6)->days();
        Artisan::call('newsletter:finish-erasures');
        Notification::assertSentToTimes($holder, ErasuresWaitingNotification::class, 2);
    }

    /** Trying says nothing new of one that cannot be read, and the run may stop before reaching it */
    public function test_one_that_cannot_be_read_is_told_without_waiting_to_be_tried(): void
    {
        $holder = $this->holder();
        $this->unreadable($this->register(self::ANA));

        $this->notices()->tellWhenDue();

        $this->assertSame([[1, ConnectionFailure::UnreadableRecord]], $this->told($holder));
    }

    /** It may wait for good: what does have a remedy is told anyway, and at once */
    public function test_one_that_cannot_be_read_never_hides_what_has_a_remedy(): void
    {
        $holder = $this->holder();
        $this->unreadable($this->register(self::ANA));
        Artisan::call('newsletter:finish-erasures');

        $this->travel(1)->days();
        $this->mailchimp->lists = ['other1' => []];
        $this->register(self::BLAS);
        Artisan::call('newsletter:finish-erasures');
        Artisan::call('newsletter:finish-erasures');
        $told = [[1, ConnectionFailure::UnreadableRecord], [2, ConnectionFailure::ListNotFound]];
        $this->assertSame($told, $this->told($holder));

        // Every week the same, whichever was tried last
        $this->travel(8)->days();
        Artisan::call('newsletter:finish-erasures');
        PendingErasureModel::query()->where('last_failure', ConnectionFailure::UnreadableRecord)->update(['last_attempt_at' => now()->addMinute()]);
        $told[] = [2, ConnectionFailure::ListNotFound];
        $this->assertSame($told, $this->told($holder));

        // With the remedy found, the other one is what is left to tell
        $this->mailchimp->lists = [self::LIST_ID => []];
        $this->travel(8)->days();
        Artisan::call('newsletter:finish-erasures');
        $told[] = [1, ConnectionFailure::UnreadableRecord];
        $this->assertSame($told, $this->told($holder));
    }

    public function test_a_sign_up_asked_for_before_the_erasure_does_not_bring_the_person_back(): void
    {
        $this->mailchimp->lists[self::LIST_ID] = [];
        $job = new SubscribeToNewsletterJob(self::ANA, 'Ana');
        $this->travel(1)->minutes();
        $this->processor()->finish($this->register(self::ANA));

        $this->subscribe($job);

        $this->assertFalse($this->mailchimp->has(self::ANA));
        $this->assertSame(0, $this->app->make(SubscribeFailureCounterInterface::class)->current());
    }

    public function test_a_job_queued_by_the_version_before_counts_as_older(): void
    {
        $this->mailchimp->lists[self::LIST_ID] = [];
        // Taken from the queue with nothing about when it was asked for
        $class = new ReflectionClass(SubscribeToNewsletterJob::class);
        $old = $class->newInstanceWithoutConstructor();
        $class->getProperty('email')->setValue($old, self::ANA);
        $class->getProperty('name')->setValue($old, null);

        $this->register(self::ANA);
        $this->subscribe($old);

        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    public function test_one_asked_for_after_it_waits_for_the_erasure_and_then_joins(): void
    {
        $this->mailchimp->lists[self::LIST_ID] = [];
        $id = $this->register(self::ANA);
        $this->travel(1)->minutes();
        $job = new SubscribeToNewsletterJob(self::ANA);
        $this->mailchimp->failure = 503;

        try {
            $this->subscribe($job);
            $this->fail('It joined before the erasure was done');
        } catch (NewsletterProviderException $exception) {
            $this->assertSame(ConnectionFailure::Unreachable, $exception->failure);
        }

        $this->mailchimp->failure = null;
        $this->subscribe($job);

        $this->assertNotNull($this->row($id)->completed_at);
        $this->assertTrue($this->mailchimp->has(self::ANA));
    }

    public function test_a_queue_stopped_for_days_never_brings_anybody_back(): void
    {
        foreach ([2, 9, 40] as $days) {
            $this->mailchimp->lists[self::LIST_ID] = [];
            $job = new SubscribeToNewsletterJob(self::ANA);
            $this->travel(1)->minutes();
            $this->processor()->finish($this->register(self::ANA));

            $this->travel($days)->days();
            Artisan::call('newsletter:finish-erasures');
            $this->subscribe($job);

            $this->assertFalse($this->mailchimp->has(self::ANA), "{$days} days");
        }
    }

    public function test_an_erasure_on_the_list_before_does_not_hold_a_sign_up_on_this_one(): void
    {
        $old = $this->app->make(PendingErasures::class)->register('oldlist1', SubscriberHash::fromEmail(self::ANA))->id;
        $this->mailchimp->lists[self::LIST_ID] = [];
        $this->travel(1)->minutes();

        $this->subscribe(new SubscribeToNewsletterJob(self::ANA));

        $this->assertTrue($this->mailchimp->has(self::ANA));
        $this->assertNull($this->row($old)->completed_at);
        $this->assertSame(0, $this->row($old)->attempts);
    }

    public function test_a_sign_up_on_its_way_never_outlives_the_erasure(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->mailchimp->lists[self::LIST_ID] = [];
        $this->mailchimp->duringSignup = function (): void {
            $this->travel(1)->seconds();
            $this->eraseAsTheCoreDoes(self::ANA);
        };

        $this->subscribe(new SubscribeToNewsletterJob(self::ANA));

        // It could not go first: the sign-up had the address
        $this->assertDatabaseHas('newsletter_pending_erasures', ['completed_at' => null, 'attempts' => 0]);
        $this->assertTrue($this->mailchimp->has(self::ANA));

        Artisan::call('newsletter:finish-erasures');
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    public function test_one_address_is_with_one_worker_at_a_time(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $id = $this->register(self::ANA);

        $failure = SubscriberLock::hold($this->row($id)->fingerprint, fn (): ?ConnectionFailure => $this->processor()->finish($id));

        $this->assertSame(ConnectionFailure::RequestFailed, $failure);
        $this->assertSame(0, $this->row($id)->attempts);
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_an_address_deleted_for_good_is_not_a_failure_of_the_provider(): void
    {
        $this->processor()->finish($this->register(self::ANA));
        $this->travel(1)->hours();

        $this->subscribe(new SubscribeToNewsletterJob(self::ANA));
        $this->assertSame(0, $this->app->make(SubscribeFailureCounterInterface::class)->current());

        // Even if Mailchimp gives another reason, while the site remembers it
        Http::swap(new Factory);
        Http::fake(['*' => Http::sequence()->push(['status' => 404], 404)->push(['title' => 'Invalid Resource'], 400)]);
        $this->subscribe(new SubscribeToNewsletterJob(self::ANA));
        $this->assertSame(0, $this->app->make(SubscribeFailureCounterInterface::class)->current());
    }

    private function unreadable(string $id): void
    {
        DB::table('newsletter_pending_erasures')->where('id', $id)->update(['subscriber_hash' => 'another key']);
    }

    /**
     * @return list<array{int, ConnectionFailure}> How many and why, in each notice
     */
    private function told(UserModel $holder): array
    {
        return array_values(Notification::sent($holder, ErasuresWaitingNotification::class)
            ->map(static fn (ErasuresWaitingNotification $notice): array => [$notice->waiting, $notice->failure])->all());
    }

    private function subscribe(SubscribeToNewsletterJob $job): void
    {
        $job->withFakeQueueInteractions()->handle(
            $this->app->make(NewsletterProviderInterface::class),
            $this->app->make(SubscribeFailureCounterInterface::class),
        );
    }

    private function check(int $attempts = 1): CheckErasedSubscriberJob
    {
        $job = new CheckErasedSubscriberJob(self::LIST_ID, FakeMailchimp::hash(self::ANA), now()->getTimestampMs())->withFakeQueueInteractions();
        $this->assertInstanceOf(FakeJob::class, $job->job);
        $job->job->attempts = $attempts;

        return $job;
    }

    private function register(string $email): string
    {
        return $this->app->make(PendingErasures::class)->register(self::LIST_ID, SubscriberHash::fromEmail($email))->id;
    }

    private function eraseAsTheCoreDoes(string $email): void
    {
        DB::transaction(fn () => $this->app->make(SubscriptionPersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail($email)));
    }

    /** As the forms do; the job is left to run later */
    private function askToJoin(string $email): SubscribeToNewsletterJob
    {
        $bus = Bus::fake([SubscribeToNewsletterJob::class]);
        $this->app->make(SubscriptionRequesterInterface::class)->request($email, null);
        $jobs = $bus->dispatched(SubscribeToNewsletterJob::class);
        $job = $jobs->last();
        $this->assertInstanceOf(SubscribeToNewsletterJob::class, $job);

        return $job;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stored(): array
    {
        return DB::table('newsletter_pending_erasures')->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    private function row(string $id): PendingErasureModel
    {
        return PendingErasureModel::query()->findOrFail($id);
    }

    private function processor(): PendingErasureProcessor
    {
        return $this->app->make(PendingErasureProcessor::class);
    }

    private function notices(): PendingErasureNotices
    {
        return $this->app->make(PendingErasureNotices::class);
    }

    private function holder(): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'newsletter_team', 'display_name' => 'Boletín']);
        $permission = PermissionModel::query()->firstOrCreate(
            ['key' => 'newsletter:newsletter.configure'],
            ['label' => 'Configurar', 'resource' => 'newsletter', 'action' => 'configure', 'module' => 'newsletter'],
        );
        $role->permissions()->attach($permission->id);
        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
