<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\RegistrationChoiceModel;

/**
 * Who ticked the box on registering and still has to verify their address (#39): the account and the
 * moment, never the address. It goes when it is taken, with the account, or after DAYS_KEPT.
 */
final readonly class RegistrationChoices
{
    /**
     * Verified later than this, the box was ticked too long ago to act on it. Never longer than the
     * erasures done are remembered: nothing would say that the address was erased since.
     */
    public const int DAYS_KEPT = PendingErasures::DAYS_KEPT_ONCE_DONE;

    /** Time for the queue to take the choice of an address already verified: what a queued sign-up may wait */
    private const int DAYS_TO_BE_TAKEN = SubscribeToNewsletterJob::DAYS_IT_MAY_WAIT;

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * The first time counts, if the work that remembers it runs again.
     */
    public function remember(string $userId, int $askedMs): void
    {
        RegistrationChoiceModel::query()->insertOrIgnore([
            'user_id' => $userId,
            'asked_ms' => $askedMs,
        ]);
    }

    public function askedAt(string $userId): ?Carbon
    {
        $choice = RegistrationChoiceModel::query()->find($userId);

        return $choice instanceof RegistrationChoiceModel ? Carbon::createFromTimestampMs($choice->asked_ms) : null;
    }

    /**
     * Takes the choice away and says when it was made: two at once never both get it, since one
     * waits for the other. Null with none, or with one too old. In the caller's transaction, so it
     * is still there if what follows fails.
     */
    public function take(string $userId): ?int
    {
        $choice = RegistrationChoiceModel::query()->whereKey($userId)->lockForUpdate()->first();

        if (! $choice instanceof RegistrationChoiceModel) {
            return null;
        }

        $this->forget($userId);

        return $choice->asked_ms < $this->oldestKept() ? null : $choice->asked_ms;
    }

    public function forget(string $userId): void
    {
        RegistrationChoiceModel::query()->whereKey($userId)->delete();
    }

    /**
     * The ones too old, and those nobody took though the address was verified days ago: the module
     * was off then, or the work failed for good. Nobody is signed up that late.
     */
    public function forgetStale(): int
    {
        $verifiedBefore = $this->timezone->toStorage(Carbon::now()->subDays(self::DAYS_TO_BE_TAKEN))->format('Y-m-d H:i:s');

        return (int) RegistrationChoiceModel::query()
            ->where(fn (Builder $choice): Builder => $choice
                ->where('asked_ms', '<', $this->oldestKept())
                ->orWhereIn('user_id', UserModel::query()->withTrashed()->where('email_verified_at', '<', $verifiedBefore)->select('id')))
            ->delete();
    }

    private function oldestKept(): int
    {
        return (int) Carbon::now()->subDays(self::DAYS_KEPT)->getTimestampMs();
    }
}
