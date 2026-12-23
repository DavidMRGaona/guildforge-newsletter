<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Integration\Registration;

use App\Application\Services\UserServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Registration\RegistrationSubscriber;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresEnvironmentVariable;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An anonymization still running when the box ticked on registering is handled, on two real
 * connections (PostgreSQL only: SQLite has no row locks). The choice must wait for it, and find the
 * account gone.
 *
 * The rows are committed, so the second connection sees them: the database is migrated again for
 * whatever test comes next.
 */
// Skipped before anything boots: with no wrapping transaction, booting on SQLite would leave the
// in-memory database marked as migrated for the next test classes
#[RequiresEnvironmentVariable('DB_CONNECTION', 'pgsql')]
final class RegistrationChoiceRaceTest extends ModuleTestCase
{
    use ConfiguresNewsletter;
    use RefreshDatabase;

    private const string SECOND = 'newsletter_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    private string $first;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->first = (string) config('database.default');
        config(['database.connections.'.self::SECOND => config('database.connections.'.$this->first)]);
        $this->configureNewsletter();
    }

    protected function tearDown(): void
    {
        try {
            // Not set when setUp() failed: nothing to undo then
            if (isset($this->first)) {
                DB::setDefaultConnection($this->first);

                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                DB::purge(self::SECOND);
            }
        } finally {
            RefreshDatabaseState::$migrated = false;

            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function accounts(): iterable
    {
        yield 'not verified yet' => [false];
        yield 'verified already' => [true];
    }

    #[DataProvider('accounts')]
    public function test_the_choice_waits_for_the_erasure_and_finds_the_account_gone(bool $verified): void
    {
        $user = UserModel::factory()->create(['email_verified_at' => $verified ? now() : null]);
        $remember = fn () => $this->app->make(RegistrationSubscriber::class)->rememberChoice($user->id);
        DB::beginTransaction();
        $this->app->make(UserServiceInterface::class)->anonymize($user->id);

        try {
            $this->onSecond($remember);
            $this->fail('It did not wait for the erasure');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('for no key update', $exception->getSql());
        }

        DB::commit();
        $this->onSecond($remember);

        $this->assertDatabaseCount('newsletter_registration_choices', 0);
        Queue::assertNotPushed(SubscribeToNewsletterJob::class);
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function onSecond(Closure $work): void
    {
        DB::setDefaultConnection(self::SECOND);

        try {
            DB::statement("SET lock_timeout = '300ms'");
            $work();
        } finally {
            DB::setDefaultConnection($this->first);
        }
    }
}
