<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;

/**
 * A subscriber the provider still has to delete for good (or did less than a month ago).
 *
 * @property string $id
 * @property string $list_id
 * @property string|null $subscriber_hash
 * @property string $fingerprint
 * @property Carbon $pending_since
 * @property int $asked_ms
 * @property int|null $signup_asked_ms
 * @property int $attempts
 * @property Carbon|null $last_attempt_at
 * @property ConnectionFailure|null $last_failure
 * @property Carbon|null $notified_at
 * @property Carbon|null $completed_at
 */
final class PendingErasureModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    protected $table = 'newsletter_pending_erasures';

    protected $guarded = [];

    protected $hidden = ['subscriber_hash', 'fingerprint'];

    /**
     * @param  Builder<PendingErasureModel>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('completed_at');
    }

    /**
     * Whom to delete, or null when that can no longer be read: the application key changed and the one
     * before was not kept (the cast tries every key the site has).
     */
    public function subscriber(): ?SubscriberHash
    {
        try {
            return SubscriberHash::fromStored((string) $this->subscriber_hash);
        } catch (DecryptException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subscriber_hash' => 'encrypted',
            'pending_since' => 'datetime',
            'asked_ms' => 'integer',
            'signup_asked_ms' => 'integer',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_failure' => ConnectionFailure::class,
            'notified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
