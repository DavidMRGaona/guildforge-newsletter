<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\DTOs;

use DateTimeImmutable;

/**
 * Everything the provider keeps of one subscriber of the list, as the personal data copy needs it.
 * Names of whoever writes the notes or answers a message are never here: they are somebody else's.
 */
final readonly class SubscriberRecord
{
    /**
     * @param  string  $status  As the provider names it (`subscribed`, `pending`, `cleaned`…)
     * @param  array<string, string|int|float|bool|DateTimeImmutable>  $facts  Single values by name; only those there are
     * @param  list<array{label: string, value: string}>  $fields  The fields of the list (name, birthday…)
     * @param  list<string>  $tags
     * @param  list<array{category: string, name: string}>  $groups
     * @param  list<array{text: string, granted: bool}>  $permissions
     * @param  list<array{text: string, written_at: ?DateTimeImmutable}>  $notes  Written about the person by the association
     * @param  list<array{type: string, at: ?DateTimeImmutable, details: array<string, string>}>  $activity
     * @param  bool  $activityCut  There is more activity than what is here
     */
    public function __construct(
        public string $status,
        public array $facts = [],
        public array $fields = [],
        public array $tags = [],
        public array $groups = [],
        public array $permissions = [],
        public array $notes = [],
        public array $activity = [],
        public bool $activityCut = false,
    ) {}
}
