<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;

/**
 * A subscriber the provider still has to delete for good (or did less than a day ago).
 *
 * @property string $id
 * @property string $list_id
 * @property string|null $subscriber_hash
 * @property string $fingerprint
 * @property Carbon $pending_since
 * @property Carbon $requested_at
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subscriber_hash' => 'encrypted',
            'pending_since' => 'datetime',
            'requested_at' => 'datetime',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_failure' => ConnectionFailure::class,
            'notified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
