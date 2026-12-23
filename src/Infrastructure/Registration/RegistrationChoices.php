<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use Illuminate\Support\Carbon;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\RegistrationChoiceModel;

/**
 * Who ticked the box on registering and still has to verify their address (#39): the account and the
 * moment, never the address. It goes when it is taken, with the account, or after DAYS_KEPT.
 */
final readonly class RegistrationChoices
{
    /** Verified later than this, the box was ticked too long ago to act on it */
    public const int DAYS_KEPT = 30;

    /**
     * The first time counts, if the work that remembers it runs again.
     */
    public function remember(string $userId): void
    {
        RegistrationChoiceModel::query()->insertOrIgnore([
            'user_id' => $userId,
            'asked_ms' => Carbon::now()->getTimestampMs(),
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

    public function forgetOld(): int
    {
        return (int) RegistrationChoiceModel::query()->where('asked_ms', '<', $this->oldestKept())->delete();
    }

    private function oldestKept(): int
    {
        return (int) Carbon::now()->subDays(self::DAYS_KEPT)->getTimestampMs();
    }
}
