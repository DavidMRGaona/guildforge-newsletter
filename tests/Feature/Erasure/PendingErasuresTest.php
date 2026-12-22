<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Erasure;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Console\Commands\FinishErasuresCommand;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureNotices;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\FinishPendingErasureJob;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Notifications\ErasuresWaitingNotification;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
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

    public function test_one_asked_for_twice_is_one(): void
    {
        $first = $this->register(self::ANA);
        $this->travel(1)->hours();
        $second = $this->register(' ANA@example.com ');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('newsletter_pending_erasures', 1);
        $this->assertSame('10:00', $this->row($first)->pending_since->format('H:i'));
        $this->assertSame('11:00', $this->row($first)->requested_at->format('H:i'));
    }

    public function test_somebody_who_came_back_can_be_erased_again(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);
        $this->assertNull(DB::table('newsletter_pending_erasures')->value('subscriber_hash'));

        // Through Mailchimp's own form
        $this->travel(2)->hours();
        $this->mailchimp->subscribe(self::ANA);
        $this->assertSame($id, $this->register(self::ANA));

        $this->assertNull($this->processor()->finish($id));
        $this->assertFalse($this->mailchimp->has(self::ANA));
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

    public function test_one_done_is_forgotten_after_a_day(): void
    {
        $id = $this->register(self::ANA);
        $this->processor()->finish($id);

        $this->travel(23)->hours();
        Artisan::call('newsletter:finish-erasures');
        $this->assertDatabaseCount('newsletter_pending_erasures', 1);

        $this->travel(2)->hours();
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

    private function subscribe(SubscribeToNewsletterJob $job): void
    {
        $job->withFakeQueueInteractions()->handle(
            $this->app->make(NewsletterProviderInterface::class),
            $this->app->make(SubscribeFailureCounterInterface::class),
        );
    }

    private function register(string $email): string
    {
        return $this->app->make(PendingErasures::class)->register(self::LIST_ID, SubscriberHash::fromEmail($email));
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
