<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An account that ticked the newsletter box on registering and has not verified its address yet.
 *
 * @property string $user_id
 * @property int $asked_ms
 */
final class RegistrationChoiceModel extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'newsletter_registration_choices';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['asked_ms' => 'integer'];
    }
}
