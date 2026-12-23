<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Carbon;
use Modules\Newsletter\Infrastructure\Registration\RegistrationChoices;

/**
 * That an account asked for the newsletter on registering, kept until it verifies its address. Apart
 * from the subscription itself: this one belongs to the account, is on the site, and is there
 * precisely while the account has no verified address.
 */
final readonly class RegistrationChoicePersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'newsletter.registration-choice';

    public function __construct(
        private RegistrationChoices $choices,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('newsletter::personal_data.registration_choice.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('newsletter::personal_data.registration_choice.category'),
            __('newsletter::personal_data.registration_choice.purpose', ['days' => RegistrationChoices::DAYS_KEPT]),
            PersonalDataLegalBasis::Consent,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $askedAt = $userId === null ? null : $this->choices->askedAt($userId);

        return $askedAt instanceof Carbon
            ? new PersonalDataExportDTO(['asked_at' => $this->timezone->iso($askedAt)], [new PersonalDataRecordDTO(
                __('newsletter::personal_data.registration_choice.label'),
                [__('newsletter::personal_data.registration_choice.asked_at') => $this->timezone->format($askedAt)],
            )])
            : PersonalDataExportDTO::nothing();
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        if ($userId !== null) {
            $this->choices->forget($userId);
        }

        return PersonalDataErasureDTO::erased();
    }
}
