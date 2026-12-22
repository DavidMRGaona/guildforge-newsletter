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
    public const int HOURS_BEFORE_TELLING = 24;

    public const int DAYS_BETWEEN_NOTICES = 7;

    private const string LOCK = 'newsletter:erasure-notices';

    private const string CONFIGURE_PERMISSION = 'newsletter:newsletter.configure';

    /** Failures that will not pass by themselves */
    private const array NEEDS_SOMEBODY = [
        ConnectionFailure::InvalidApiKey,
        ConnectionFailure::ListNotFound,
        ConnectionFailure::NotConfigured,
        ConnectionFailure::UnreadableRecord,
    ];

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
        $now = Carbon::now();
        $due = PendingErasureModel::query()->waiting()->whereNotNull('last_failure')
            ->where(fn ($query) => $query
                ->whereIn('last_failure', self::NEEDS_SOMEBODY)
                ->orWhere('pending_since', '<=', $this->timezone->toStorage($now->copy()->subHours(self::HOURS_BEFORE_TELLING))));

        $toldLately = PendingErasureModel::query()->waiting()
            ->where('notified_at', '>', $this->timezone->toStorage($now->copy()->subDays(self::DAYS_BETWEEN_NOTICES)))
            ->exists();

        if ($toldLately || ! $due->exists()) {
            return;
        }

        $people = $this->holders->usersWhoCan(self::CONFIGURE_PERMISSION);

        if ($people->isEmpty()) {
            Log::error('Newsletter: subscribers still have to be deleted from the provider and nobody can configure it');

            return;
        }

        $summary = $this->erasures->summary();
        Notification::send($people, new ErasuresWaitingNotification($summary->waiting, $summary->lastFailure ?? ConnectionFailure::RequestFailed));

        // Every one waiting: the notice counted them all
        PendingErasureModel::query()->waiting()->update(['notified_at' => $this->timezone->toStorage($now)]);
    }
}
