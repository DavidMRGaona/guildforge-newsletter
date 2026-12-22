<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Locale;
use Modules\Newsletter\Application\DTOs\SubscriberRecord;

/**
 * What Mailchimp keeps of a subscriber, as the copy hands it over: its own values for the JSON file,
 * and words for the readable page.
 */
final readonly class SubscriberRecordExport
{
    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    public function of(SubscriberRecord $record, ?string $listName): PersonalDataExportDTO
    {
        return new PersonalDataExportDTO(
            [
                'list' => $listName,
                'status' => $record->status,
                ...array_map(fn (string|int|float|bool|DateTimeImmutable $value): mixed => $value instanceof DateTimeImmutable ? $this->timezone->iso($value) : $value, $record->facts),
                'fields' => $record->fields,
                'tags' => $record->tags,
                'groups' => $record->groups,
                'permissions' => $record->permissions,
                'notes' => array_map(fn (array $note): array => [...$note, 'written_at' => $this->timezone->iso($note['written_at'])], $record->notes),
                'activity' => array_map(fn (array $entry): array => [...$entry, 'at' => $this->timezone->iso($entry['at'])], $record->activity),
                'activity_cut' => $record->activityCut,
            ],
            [
                $this->subscription($record, $listName),
                ...$this->lists($record),
                ...$this->notes($record),
                ...$this->activity($record),
            ],
        );
    }

    private function subscription(SubscriberRecord $record, ?string $listName): PersonalDataRecordDTO
    {
        $fields = [
            $this->text('fields.list') => $listName ?? $this->text('values.none'),
            $this->text('fields.status') => $this->named('statuses', $record->status),
        ];

        foreach ($record->facts as $name => $value) {
            $fields[$this->text('facts.'.$name)] = $this->fact($name, $value);
        }

        if ($record->activityCut) {
            $fields[$this->text('fields.activity')] = $this->text('activity_cut', ['count' => count($record->activity)]);
        }

        return new PersonalDataRecordDTO($this->text('records.subscription'), $fields);
    }

    private function fact(string $name, string|int|float|bool|DateTimeImmutable $value): string
    {
        return match (true) {
            $value instanceof DateTimeImmutable => $this->timezone->format($value),
            is_bool($value) => $this->text($value ? 'values.yes' : 'values.no'),
            $name === 'open_rate', $name === 'click_rate' => round((float) $value * 100, 1).' %',
            $name === 'phone_status' => $this->named('phone_statuses', (string) $value),
            $name === 'email_type' => $this->named('email_types', (string) $value),
            $name === 'language' => (string) (Locale::getDisplayLanguage((string) $value, app()->getLocale()) ?: $value),
            $name === 'country' => (string) (Locale::getDisplayRegion('-'.$value, app()->getLocale()) ?: $value),
            default => (string) $value,
        };
    }

    /**
     * The fields, tags, groups and permissions, one record each, only those there are.
     *
     * @return list<PersonalDataRecordDTO>
     */
    private function lists(SubscriberRecord $record): array
    {
        $records = [];

        if ($record->fields !== []) {
            $fields = [];

            foreach ($record->fields as $field) {
                $fields = $this->with($fields, $field['label'], $field['value']);
            }

            $records[] = new PersonalDataRecordDTO($this->text('records.fields'), $fields);
        }

        $sorted = [];

        if ($record->tags !== []) {
            $sorted[$this->text('fields.tags')] = implode(', ', $record->tags);
        }

        foreach (collect($record->groups)->groupBy('category') as $category => $groups) {
            $names = $groups->map(fn (array $group): string => $group['name'] === '' ? $this->text('values.unnamed_group') : $group['name'])->implode(', ');
            $sorted = $this->with($sorted, (string) $category === '' ? $this->text('fields.groups') : (string) $category, $names);
        }

        if ($sorted !== []) {
            $records[] = new PersonalDataRecordDTO($this->text('records.groups'), $sorted);
        }

        if ($record->permissions !== []) {
            $permissions = [];

            foreach ($record->permissions as $permission) {
                $permissions = $this->with($permissions, $permission['text'], $this->text($permission['granted'] ? 'values.yes' : 'values.no'));
            }

            $records[] = new PersonalDataRecordDTO($this->text('records.permissions'), $permissions);
        }

        return $records;
    }

    /**
     * @return list<PersonalDataRecordDTO>
     */
    private function notes(SubscriberRecord $record): array
    {
        return array_map(fn (array $note): PersonalDataRecordDTO => new PersonalDataRecordDTO($this->text('records.note'), [
            $this->text('fields.date') => $this->when($note['written_at']),
            $this->text('fields.note') => $note['text'],
        ]), $record->notes);
    }

    /**
     * @return list<PersonalDataRecordDTO>
     */
    private function activity(SubscriberRecord $record): array
    {
        return array_map(function (array $entry): PersonalDataRecordDTO {
            $fields = [$this->text('fields.date') => $this->when($entry['at'])];

            foreach ($entry['details'] as $name => $value) {
                $fields[$this->text('activity_details.'.$name)] = $name === 'bounce' ? $this->named('bounces', $value) : $value;
            }

            return new PersonalDataRecordDTO($this->named('activities', $entry['type']), $fields);
        }, $record->activity);
    }

    /**
     * The labels are written in Mailchimp: two may be the same, or a number alone, which PHP would
     * not keep as text.
     *
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function with(array $fields, string $label, string $value): array
    {
        $label = trim($label) === '' || is_numeric($label) ? $this->text('fields.numbered', ['name' => $label]) : $label;
        $unique = $label;

        for ($copy = 2; isset($fields[$unique]); $copy++) {
            $unique = "{$label} ({$copy})";
        }

        $fields[$unique] = $value;

        return $fields;
    }

    /**
     * One Mailchimp adds later and has no name here is still said, never as its key.
     */
    private function named(string $group, string $value): string
    {
        $key = "newsletter::personal_data.{$group}.{$value}";

        return Lang::has($key) ? __($key) : $this->text("{$group}.other", ['value' => Str::of($value)->replace(['_', '-'], ' ')->toString()]);
    }

    private function when(?DateTimeImmutable $instant): string
    {
        return $instant instanceof DateTimeImmutable ? $this->timezone->format($instant) : $this->text('values.none');
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return __('newsletter::personal_data.'.$key, $replace);
    }
}
