<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Registration;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\RegistrationFieldsSubmitted;
use App\Domain\Events\UserEmailVerified;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Console\Commands\ForgetRegistrationChoicesCommand;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\PersonalData\SubscriptionPersonalDataSource;
use Modules\Newsletter\Infrastructure\Registration\SubscribeAfterRegistration;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnceVerified;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whoever ticks the box on registering joins the list once their address is verified, never before
 * (#39): an address nobody proved theirs would stay on the list with nobody able to erase it.
 */
final class SubscribeOnceVerifiedTest extends ModuleTestCase
{
    use ConfiguresNewsletter;

    private const string KEY = 'newsletter.subscribe';

    private const string TABLE = 'newsletter_registration_choices';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->configureNewsletter();
    }

    public function test_both_listeners_are_registered_queued_and_wait_for_the_commit(): void
    {
        foreach ([RegistrationFieldsSubmitted::class => SubscribeAfterRegistration::class, UserEmailVerified::class => SubscribeOnceVerified::class] as $event => $listener) {
            $this->assertNotEmpty($this->app['events']->getListeners($event), $event);
            $this->assertContains(ShouldQueue::class, class_implements($listener) ?: []);
            $this->assertTrue($this->app->make($listener)->afterCommit);
            $this->assertSame([30, 120, 600], $this->app->make($listener)->backoff());
        }
    }

    public function test_verifying_the_address_on_the_site_reaches_the_listener(): void
    {
        $user = $this->registered(ticked: true);

        UserModel::query()->findOrFail($user->id)->markEmailAsVerified();

        Queue::assertPushed(CallQueuedListener::class, static fn (CallQueuedListener $job): bool => $job->class === SubscribeOnceVerified::class);
    }

    public function test_nothing_is_asked_until_the_address_is_verified(): void
    {
        $user = $this->registered(ticked: true);

        $this->assertNoNewsletterJobPushed();
        // Only whose it is and when, never the address nor the name
        $this->assertSame(['user_id', 'asked_ms'], array_keys((array) DB::table(self::TABLE)->sole()));

        $this->verify($user);

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
        Queue::assertPushed(SubscribeToNewsletterJob::class, static fn (SubscribeToNewsletterJob $job): bool => $job->email === 'ana@example.com' && $job->name === 'Ana Ejemplo');
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_an_address_already_verified_is_asked_for_at_once(): void
    {
        $this->registered(ticked: true, verified: true);

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_the_subscription_goes_to_the_address_that_was_verified(): void
    {
        $user = $this->registered(ticked: true);
        // They mistyped it, and changed it in their profile before verifying it
        $user->forceFill(['pending_email' => 'ana.ejemplo@example.com'])->save();

        $this->actingAs($user)->get(URL::temporarySignedRoute('verification.pending-email', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1('ana.ejemplo@example.com'),
        ]))->assertSessionHas('success');
        Queue::pushed(CallQueuedListener::class, static fn (CallQueuedListener $job): bool => $job->class === SubscribeOnceVerified::class)
            ->each(function (CallQueuedListener $job): void {
                $job->setJob(new FakeJob);
                $job->handle($this->app);
            });

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
        Queue::assertPushed(SubscribeToNewsletterJob::class, static fn (SubscribeToNewsletterJob $job): bool => $job->email === 'ana.ejemplo@example.com');
    }

    public function test_it_counts_from_the_registration_not_from_the_queue(): void
    {
        $user = $this->account();
        $this->travel(2)->hours();

        $this->submit($user, ticked: true);

        $this->assertSame($user->created_at?->getTimestampMs(), (int) DB::table(self::TABLE)->sole()->asked_ms);
    }

    public function test_a_deactivated_account_is_neither_remembered_nor_signed_up(): void
    {
        $gone = $this->account('gone@example.com');
        $gone->delete();
        $this->submit($gone, ticked: true);
        $this->assertDatabaseCount(self::TABLE, 0);

        $user = $this->registered(ticked: true);
        $user->delete();
        $this->verify($user);

        $this->assertNoNewsletterJobPushed();
    }

    public function test_an_account_nobody_ticked_the_box_for_is_not_signed_up_when_verified(): void
    {
        // As one created from the panel and marked as verified
        $user = UserModel::factory()->create();

        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));

        $this->assertNoNewsletterJobPushed();
    }

    public function test_nothing_is_asked_while_impersonating(): void
    {
        $this->mock(ImpersonationContextInterface::class)->shouldReceive('isActive')->andReturnTrue();

        $this->registered(ticked: true, verified: true);

        $this->assertNoNewsletterJobPushed();
    }

    public function test_it_is_asked_for_once_whatever_the_order_of_the_queue(): void
    {
        $user = $this->account();
        $this->markVerified($user);

        // The verification was handled first: it found nothing to do
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));
        $this->assertNoNewsletterJobPushed();
        $this->submit($user, ticked: true);
        // Verified again: a new address, months later
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
    }

    public function test_a_verification_that_did_not_hold_asks_for_nothing(): void
    {
        $user = $this->registered(ticked: true);

        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));

        $this->assertNoNewsletterJobPushed();
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_an_unticked_box_leaves_nothing_and_asks_for_nothing(): void
    {
        $user = $this->registered(ticked: false);
        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($user->id, []));
        $this->assertDatabaseCount(self::TABLE, 0);

        $this->verify($user);

        $this->assertNoNewsletterJobPushed();
    }

    public function test_an_account_that_no_longer_exists_leaves_nothing(): void
    {
        $gone = '00000000-0000-7000-8000-000000000000';

        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($gone, [self::KEY => true]));
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($gone));

        $this->assertNoNewsletterJobPushed();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_a_newsletter_not_available_when_registering_leaves_nothing(): void
    {
        $this->makeUnavailable();

        $this->registered(ticked: true);

        $this->assertDatabaseCount(self::TABLE, 0);
        $this->assertNoNewsletterJobPushed();
    }

    public function test_a_newsletter_not_available_when_verifying_forgets_the_choice(): void
    {
        $user = $this->registered(ticked: true);
        $this->makeUnavailable();

        $this->verify($user);

        // Nobody is signed up out of the blue once it comes back: they can ask from their account
        $this->assertNoNewsletterJobPushed();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_an_erasure_of_the_address_asked_for_after_ticking_goes_first(): void
    {
        $user = $this->registered(ticked: true);
        $this->travel(5)->minutes();
        DB::transaction(fn () => $this->app->make(SubscriptionPersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('ana@example.com')));
        $this->travel(5)->minutes();

        $this->verify($user);

        Queue::assertNotPushed(SubscribeToNewsletterJob::class);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_an_erasure_done_and_long_past_still_counts_when_they_verify(): void
    {
        $user = $this->registered(ticked: true);
        $this->travel(1)->days();
        $this->eraseAddress(done: true);
        $this->travel(27)->days();
        $this->app->make(PendingErasures::class)->forgetDone();

        $this->verify($user);

        Queue::assertNotPushed(SubscribeToNewsletterJob::class);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_an_erasure_asked_for_again_after_ticking_counts_though_one_was_done_before(): void
    {
        $this->eraseAddress(done: true);
        $this->travel(1)->days();
        $user = $this->registered(ticked: true);
        $this->travel(1)->days();
        $this->eraseAddress(done: false);
        $this->travel(1)->days();

        $this->verify($user);

        Queue::assertNotPushed(SubscribeToNewsletterJob::class);
    }

    public function test_an_erasure_before_ticking_does_not_stop_it_and_notes_the_sign_up(): void
    {
        DB::transaction(fn () => $this->app->make(SubscriptionPersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('ana@example.com')));
        $this->travel(5)->minutes();

        $user = $this->registered(ticked: true);
        $this->verify($user);

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
        $this->assertNotNull(DB::table('newsletter_pending_erasures')->sole()->signup_asked_ms);
    }

    public function test_a_choice_nobody_verified_in_time_no_longer_counts(): void
    {
        $user = $this->registered(ticked: true);
        $this->travel(31)->days();

        $this->verify($user);

        $this->assertNoNewsletterJobPushed();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_the_daily_command_forgets_only_the_old_choices(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(ForgetRegistrationChoicesCommand::class));
        $this->registered(ticked: true, email: 'old@example.com');
        $this->travel(29)->days();
        $recent = $this->registered(ticked: true, email: 'recent@example.com');

        $this->assertSame(0, Artisan::call('newsletter:forget-registration-choices'));
        $this->assertDatabaseCount(self::TABLE, 2);

        $this->travel(2)->days();
        $this->assertSame(0, Artisan::call('newsletter:forget-registration-choices'));
        $this->assertSame($recent->id, DB::table(self::TABLE)->sole()->user_id);
    }

    public function test_a_choice_nobody_took_is_forgotten_and_nobody_is_signed_up_late(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(ForgetRegistrationChoicesCommand::class));
        // Verified while the module was off: nobody heard of it
        $user = $this->registered(ticked: true);
        $this->markVerified($user);

        // The queue may still be on its way
        Artisan::call('newsletter:forget-registration-choices');
        $this->assertDatabaseCount(self::TABLE, 1);

        $this->travel(8)->days();
        Artisan::call('newsletter:forget-registration-choices');
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));
        $this->assertNoNewsletterJobPushed();
    }

    public function test_a_queue_stopped_for_a_weekend_does_not_lose_the_choice(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(ForgetRegistrationChoicesCommand::class));
        $user = $this->registered(ticked: true);
        $this->markVerified($user);

        $this->travel(2)->days();
        Artisan::call('newsletter:forget-registration-choices');
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));

        Queue::assertPushed(SubscribeToNewsletterJob::class, 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waysToGo(): array
    {
        return ['anonymized' => ['anonymize'], 'deleted for good' => ['delete']];
    }

    #[DataProvider('waysToGo')]
    public function test_the_choice_goes_with_the_account(string $way): void
    {
        $user = $this->registered(ticked: true);

        $way === 'anonymize'
            ? $this->app->make(UserServiceInterface::class)->anonymize($user->id)
            : $user->forceDelete();

        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_a_request_that_fails_keeps_the_choice_for_the_next_try(): void
    {
        $user = $this->registered(ticked: true);
        $this->markVerified($user);
        $requester = $this->createStub(SubscriptionRequesterInterface::class);
        $requester->method('request')->willThrowException(new RuntimeException('no queue'));
        $this->app->instance(SubscriptionRequesterInterface::class, $requester);

        try {
            $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));
            $this->fail('The worker must see the failure to try again.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no queue', $exception->getMessage());
        }

        $this->assertDatabaseCount(self::TABLE, 1);
    }

    private function eraseAddress(bool $done): void
    {
        DB::transaction(fn () => $this->app->make(SubscriptionPersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('ana@example.com')));

        if ($done) {
            PendingErasureModel::query()->sole()->fill(['subscriber_hash' => null, 'completed_at' => now()])->save();
        }
    }

    private function registered(bool $ticked, bool $verified = false, string $email = 'ana@example.com'): UserModel
    {
        $user = $this->account($email);

        if ($verified) {
            $this->markVerified($user);
        }

        $this->submit($user, $ticked);

        return $user;
    }

    private function account(string $email = 'ana@example.com'): UserModel
    {
        return UserModel::factory()->unverified()->create(['email' => $email, 'name' => 'Ana Ejemplo Apellido', 'display_name' => 'Ana Ejemplo']);
    }

    private function submit(UserModel $user, bool $ticked): void
    {
        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($user->id, [self::KEY => $ticked]));
    }

    private function verify(UserModel $user): void
    {
        $this->markVerified($user);
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($user->id));
    }

    private function markVerified(UserModel $user): void
    {
        $user->forceFill(['email_verified_at' => now()])->save();
    }

    private function makeUnavailable(): void
    {
        $this->configureNewsletter(lastCheckOk: false);
        $this->app->forgetInstance(NewsletterAvailabilityInterface::class);
    }
}
