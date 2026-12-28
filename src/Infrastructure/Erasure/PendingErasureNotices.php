<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Notifications\ErasuresWaitingNotification;
use Throwable;

/**
 * Tells whoever configures the newsletter that the provider still keeps people whose data was
 * erased here: at once when only they can fix it (the key, the list), after a day otherwise, and
 * again every week while any is left. One notice for all of them, with how many and why, never whose.
 */
final readonly class PendingErasureNotices
{
    public const int DAYS_BETWEEN_NOTICES = 7;

    private const string LOCK = 'newsletter:erasure-notices';

    private const string CONFIGURE_PERMISSION = 'newsletter:newsletter.configure';

    public function __construct(
        private PendingErasures $erasures,
        private PermissionHolderFinder $holders,
        private ImpersonationContextInterface $impersonation,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * Never throws: what could not be told is told on the next run.
     */
    public function tellWhenDue(): void
    {
        if ($this->impersonation->isActive()) {
            return;
        }

        try {
            Cache::lock(self::LOCK, 60)->get(function (): void {
                $this->tell();
            });
        } catch (Throwable $exception) {
            Log::error('Newsletter: nobody could be told of subscribers still to be deleted', ['exception' => $exception::class]);
        }
    }

    private function tell(): void
    {
        $waiting = $this->erasures->waiting();
        $reason = $waiting->reasonToTell();

        if (! $reason instanceof ConnectionFailure) {
            return;
        }

        $now = Carbon::now();
        $lately = $now->copy()->subDays(self::DAYS_BETWEEN_NOTICES);
        // A notice of the ones that cannot be read says nothing of the others: theirs does not wait for it
        $told = $reason === ConnectionFailure::UnreadableRecord ? $waiting->all : $waiting->readable;

        if ($told->contains(static fn (PendingErasureModel $erasure): bool => $erasure->notified_at !== null && $erasure->notified_at > $lately)) {
            return;
        }

        $people = $this->holders->usersWhoCan(self::CONFIGURE_PERMISSION);

        if ($people->isEmpty()) {
            Log::error('Newsletter: subscribers still have to be deleted from the provider and nobody can configure it');

            return;
        }

        Notification::send($people, new ErasuresWaitingNotification($waiting->all->count(), $reason));

        // The ones it speaks of. The settings it leads to show the unreadable ones too, so then all of them
        $spokenOf = $reason === ConnectionFailure::UnreadableRecord ? $waiting->unreadable : $waiting->all;
        PendingErasureModel::query()->waiting()->whereKey($spokenOf->modelKeys())->update(['notified_at' => $this->timezone->toStorage($now)]);
    }
}
