<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Erasure;

use App\Application\Services\SettingsServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\ErasureRegistration;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use Modules\Newsletter\Infrastructure\Support\SubscriberLock;
use Modules\Newsletter\Tests\Support\ChangesApplicationKey;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The application key changes with erasures still waiting (#40): with the one before kept, nothing is
 * lost; without it, they are told apart, since the site no longer knows whose they were.
 */
final class ApplicationKeyChangeTest extends ModuleTestCase
{
    use ChangesApplicationKey;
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
        $this->mailchimp = FakeMailchimp::start();
        $this->configureNewsletter();
        $this->mailchimp->subscribe(self::ANA);
        $this->mailchimp->subscribe(self::BLAS);
    }

    public function test_with_the_key_before_kept_they_are_deleted_as_always(): void
    {
        $id = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: true);

        $this->assertTrue($this->erasures()->waiting()->unreadable->isEmpty());
        $this->assertNull($this->processor()->finish($id));
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    public function test_with_the_key_before_kept_one_asked_for_again_is_recognised(): void
    {
        $id = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: true);

        $again = $this->erasures()->register(self::LIST_ID, SubscriberHash::fromEmail(self::ANA));

        $this->assertSame($id, $again->id);
        $this->assertSame(ErasureRegistration::AlreadyWaiting, $again->registration);
        $this->assertSame(1, PendingErasureModel::query()->count());
    }

    public function test_with_the_key_before_kept_a_sign_up_asked_for_before_the_erasure_still_does_not_count(): void
    {
        $askedMs = now()->subMinute()->getTimestampMs();
        $this->processor()->finish($this->register(self::ANA));
        $this->changeKey(keepingTheOneBefore: true);
        $ana = SubscriberHash::fromEmail(self::ANA);

        $this->assertTrue($this->erasures()->erasedSince($ana, $askedMs));
        $this->assertTrue($this->erasures()->deletedFrom(self::LIST_ID, $ana));
        $this->assertFalse($this->erasures()->erasedSince(SubscriberHash::fromEmail(self::BLAS), $askedMs));
    }

    /** The lock is by address, whatever the key that signed what was written down */
    public function test_with_the_key_before_kept_an_erasure_and_a_sign_up_never_cross(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $id = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: true);

        $failure = SubscriberLock::hold(
            SubscriberFingerprint::of(SubscriberHash::fromEmail(self::ANA)),
            fn (): ?ConnectionFailure => $this->processor()->finish($id),
        );

        $this->assertSame(ConnectionFailure::RequestFailed, $failure);
        $this->assertSame([], $this->mailchimp->requests);
    }

    public function test_with_the_key_before_kept_a_sign_up_finishes_the_erasure_first(): void
    {
        $id = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: true);
        $this->travel(1)->minutes();

        new SubscribeToNewsletterJob(self::ANA)->withFakeQueueInteractions()->handle(
            $this->app->make(NewsletterProviderInterface::class),
            $this->app->make(SubscribeFailureCounterInterface::class),
        );

        $this->assertNotNull(PendingErasureModel::query()->findOrFail($id)->completed_at);
    }

    public function test_when_there_is_one_for_each_key_the_last_one_asked_for_counts(): void
    {
        $this->processor()->finish($this->register(self::ANA));
        $before = config('app.key');
        $this->changeKey(keepingTheOneBefore: false);
        $this->travel(1)->minutes();
        $latest = $this->register(self::ANA);
        $this->assertSame(2, PendingErasureModel::query()->count());

        // The key before turned up afterwards
        config(['app.previous_keys' => [$before]]);
        $again = $this->erasures()->register(self::LIST_ID, SubscriberHash::fromEmail(self::ANA));

        $this->assertSame($latest, $again->id);
        $this->assertSame(ErasureRegistration::AlreadyWaiting, $again->registration);
    }

    public function test_without_the_key_before_they_are_told_apart_from_the_rest(): void
    {
        $lost = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: false);
        $this->register(self::BLAS);

        $this->assertSame([$lost], $this->erasures()->waiting()->unreadable->modelKeys());

        $this->assertSame(1, $this->processor()->finishAll());

        $this->assertTrue($this->mailchimp->has(self::ANA));
        $this->assertFalse($this->mailchimp->has(self::BLAS));
        $this->assertSame([$lost], $this->erasures()->waiting()->unreadable->modelKeys());
        $this->assertSame(ConnectionFailure::UnreadableRecord, PendingErasureModel::query()->findOrFail($lost)->last_failure);
    }

    public function test_only_those_that_wait_are_looked_at(): void
    {
        $this->processor()->finish($this->register(self::ANA));

        $this->assertTrue($this->erasures()->waiting()->unreadable->isEmpty());
    }

    /**
     * Whoever deleted the unreadable ones by hand says nothing of the rest, which are still there, and
     * the other way round: each is given up apart, tried already or not.
     */
    public function test_the_unreadable_ones_and_the_overdue_ones_are_given_up_apart(): void
    {
        $lost = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: false);
        $overdue = $this->register(self::BLAS);
        $this->mailchimp->failure = 401;
        $this->processor()->finish($overdue);
        $this->processor()->finish($lost);
        PendingErasureModel::query()->whereKey($lost)->update(['last_failure' => ConnectionFailure::InvalidApiKey]);

        $this->assertSame([$overdue], $this->erasures()->waiting()->overdue->modelKeys());
        $this->assertSame([$overdue => 'invalid_api_key'], $this->erasures()->giveUpOn([$lost, $overdue]));
        $this->assertSame([$lost], $this->erasures()->waiting()->unreadable->modelKeys());

        PendingErasureModel::query()->whereKey($overdue)->update(['subscriber_hash' => Crypt::encryptString(FakeMailchimp::hash(self::BLAS)), 'completed_at' => null]);
        $this->assertSame([$lost => 'unreadable_record'], $this->erasures()->giveUpOnUnreadable([$lost, $overdue]));
        $this->assertNull(PendingErasureModel::query()->findOrFail($overdue)->completed_at);
    }

    public function test_one_that_cannot_be_read_may_be_given_up_before_it_is_tried(): void
    {
        $lost = $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: false);

        $this->assertSame([], $this->erasures()->waiting()->overdue->modelKeys());
        $this->assertSame([$lost => 'unreadable_record'], $this->erasures()->giveUpOnUnreadable([$lost]));
        $this->assertNotNull(PendingErasureModel::query()->findOrFail($lost)->completed_at);
    }

    /** Between opening the dialog and confirming it the key before came back */
    public function test_one_that_can_be_read_again_is_not_given_up(): void
    {
        $id = $this->register(self::ANA);
        $before = config('app.key');
        $this->changeKey(keepingTheOneBefore: false);
        $ids = $this->erasures()->waiting()->unreadable->modelKeys();
        $this->assertSame([$id], $ids);

        config(['app.previous_keys' => [$before]]);
        $this->renewEncrypter();

        $this->assertSame([], $this->erasures()->giveUpOnUnreadable([$id]));
        $this->assertNull(PendingErasureModel::query()->findOrFail($id)->completed_at);
    }

    /**
     * @return iterable<string, array{bool, ConnectionFailure}>
     */
    public static function runsWhileTheKeyWasMissing(): iterable
    {
        yield 'the key of Mailchimp was written again' => [true, ConnectionFailure::UnreadableRecord];
        yield 'the key of Mailchimp could not be read either' => [false, ConnectionFailure::NotConfigured];
    }

    /**
     * The hourly run failed because the key before was missing. Once it is back the site does it by itself
     * on the next one: until then nobody is offered to count them as deleted, however long they waited.
     */
    #[DataProvider('runsWhileTheKeyWasMissing')]
    public function test_a_failure_the_key_before_puts_right_is_not_held_against_them(bool $mailchimpWrittenAgain, ConnectionFailure $failure): void
    {
        $id = $this->register(self::ANA);
        $before = config('app.key');
        $this->changeApplicationKey(keepingTheOneBefore: false);
        if ($mailchimpWrittenAgain) {
            $this->configureNewsletter();
        }
        $this->processor()->finishAll();
        $this->assertSame($failure, PendingErasureModel::query()->findOrFail($id)->last_failure);
        $this->assertSame([$id], $this->erasures()->waiting()->unreadable->modelKeys());

        if ($mailchimpWrittenAgain) {
            config(['app.previous_keys' => [$before]]);
        } else {
            config(['app.previous_keys' => [config('app.key')], 'app.key' => $before]);
        }
        $this->renewEncrypter();
        $this->travel(2)->days();

        $this->assertSame([], $this->erasures()->waiting()->unreadable->modelKeys());
        $this->assertSame([], $this->erasures()->waiting()->overdue->modelKeys());
        $this->assertSame([], $this->erasures()->giveUpOn([$id]));
        $this->assertSame([], $this->erasures()->giveUpOnUnreadable([$id]));
        $this->assertNull($this->erasures()->waiting()->lastFailure());
        $this->assertNull($this->erasures()->waiting()->reasonToTell());

        $this->assertSame(0, $this->processor()->finishAll());
        $this->assertFalse($this->mailchimp->has(self::ANA));
    }

    /** With no key of Mailchimp saved it does need somebody, readable or not */
    public function test_one_that_waits_for_settings_still_missing_stays_overdue(): void
    {
        $id = $this->register(self::ANA);
        DB::table('settings')->where('key', 'module_settings:newsletter')->delete();
        $this->app->make(SettingsServiceInterface::class)->clearCache();
        $this->app->forgetScopedInstances();
        $this->processor()->finishAll();

        $this->assertSame([$id], $this->erasures()->waiting()->overdue->modelKeys());
        $this->assertSame(ConnectionFailure::NotConfigured, $this->erasures()->waiting()->lastFailure());
    }

    /** The reason of the others: the callout says already what happens to these */
    public function test_the_last_failure_is_never_the_one_of_those_that_cannot_be_read(): void
    {
        $this->register(self::ANA);
        $this->changeKey(keepingTheOneBefore: false);
        $this->processor()->finishAll();
        $this->assertNull($this->erasures()->waiting()->lastFailure());

        $overdue = $this->register(self::BLAS);
        $this->mailchimp->failure = 401;
        $this->processor()->finish($overdue);
        $this->travel(1)->hours();
        $this->processor()->finishAll();

        $this->assertSame(ConnectionFailure::InvalidApiKey, $this->erasures()->waiting()->lastFailure());
    }

    public function test_one_broken_by_hand_is_not_read_either(): void
    {
        $id = $this->register(self::ANA);
        DB::table('newsletter_pending_erasures')->update(['subscriber_hash' => null]);

        $this->assertSame([$id], $this->erasures()->waiting()->unreadable->modelKeys());
    }

    /** The key of Mailchimp is encrypted with it too: somebody writes it again */
    private function changeKey(bool $keepingTheOneBefore): void
    {
        $this->changeApplicationKey($keepingTheOneBefore);
        $this->configureNewsletter();
    }

    private function register(string $email): string
    {
        return $this->erasures()->register(self::LIST_ID, SubscriberHash::fromEmail($email))->id;
    }

    private function erasures(): PendingErasures
    {
        return $this->app->make(PendingErasures::class);
    }

    private function processor(): PendingErasureProcessor
    {
        return $this->app->make(PendingErasureProcessor::class);
    }
}
