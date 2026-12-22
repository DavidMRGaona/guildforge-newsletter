<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Application\DTOs\NewsletterSettings;
use Modules\Newsletter\Application\DTOs\SubscriberRecord;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Domain\Enums\ErasureRegistration;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\CheckErasedSubscriberJob;
use Modules\Newsletter\Infrastructure\Jobs\FinishPendingErasureJob;
use Modules\Newsletter\Infrastructure\Services\ProfileNewsletterService;
use SensitiveParameter;
use Throwable;

/**
 * The newsletter subscription (core#1055). The site keeps no subscribers: the list is in Mailchimp,
 * so this hands over what Mailchimp keeps of the address and has it deleted there for good. Only on
 * the list chosen in the settings, the one the site subscribes people to.
 *
 * Handing over asks Mailchimp, and fails when it does not answer: a copy never says there is no
 * subscription without knowing it. Erasing only writes down, in the caller's transaction, that the
 * subscriber has to be deleted; Mailchimp is asked once it commits, and again until it is done
 * (PendingErasureProcessor). Asked for twice, the second changes nothing stored unless the person
 * came back in between. So a provider that is down never keeps the rest of the data.
 *
 * A subscription belongs to an address, never to an account: an account with no verified address
 * has none here, since whoever registered with it may not be its owner.
 */
final readonly class SubscriptionPersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'newsletter.subscription';

    public function __construct(
        private NewsletterSettingsRepositoryInterface $settings,
        private NewsletterProviderFactoryInterface $factory,
        private PendingErasures $erasures,
        private SubscriberRecordExport $export,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('newsletter::personal_data.label');
    }

    public function describe(): array
    {
        return array_map(static fn (string $category): PersonalDataCategoryDTO => new PersonalDataCategoryDTO(
            __("newsletter::personal_data.categories.{$category}"),
            __("newsletter::personal_data.categories.{$category}_purpose"),
            PersonalDataLegalBasis::Consent,
        ), ['subscription', 'provider']);
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $email = $subject->email();
        $settings = $email === null ? null : $this->settings->current();

        if ($email === null || ! $settings instanceof NewsletterSettings || ! $settings->apiKey instanceof MailchimpApiKey || $settings->listId === null) {
            return PersonalDataExportDTO::nothing();
        }

        $record = $this->factory->subscriberData($settings->apiKey)->record($settings->listId, SubscriberHash::fromEmail($email));

        return $record instanceof SubscriberRecord
            ? $this->export->of($record, $settings->listName)
            : PersonalDataExportDTO::nothing();
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $email = $subject->email();

        if ($email === null) {
            return PersonalDataErasureDTO::erased();
        }

        $settings = $this->settings->current();

        // Nobody was ever sent anywhere
        if (! $settings->apiKey instanceof MailchimpApiKey || $settings->listId === null) {
            return PersonalDataErasureDTO::erased();
        }

        $listId = $settings->listId;
        $subscriber = SubscriberHash::fromEmail($email);
        $erasure = $this->erasures->register($listId, $subscriber);
        $userId = $subject->userId();

        DB::afterCommit(function () use ($erasure, $listId, $subscriber, $userId, $email): void {
            $this->forgetRemembered($userId, $email);

            try {
                match ($erasure->registration) {
                    ErasureRegistration::Waiting => FinishPendingErasureJob::dispatch($erasure->id),
                    // Nothing was written: they may have come back through the provider's form
                    ErasureRegistration::AlreadyDone => CheckErasedSubscriberJob::dispatch($listId, $subscriber->value(), $erasure->askedMs),
                    // Its own job, or the hourly command, deletes them whatever they did since
                    ErasureRegistration::AlreadyWaiting => null,
                };
            } catch (Throwable $exception) {
                // The hourly command finds what waits; for one already done, see CheckErasedSubscriberJob
                Log::error('Newsletter: deleting a subscriber could not be queued', [
                    'erasure_id' => $erasure->id,
                    'exception' => $exception::class,
                ]);
            }
        });

        return PersonalDataErasureDTO::erased();
    }

    /**
     * What the profile remembered of the address for a few minutes.
     */
    private function forgetRemembered(?string $userId, #[SensitiveParameter] string $email): void
    {
        try {
            Cache::forget(ProfileNewsletterService::joinedAgainKey($email));

            if ($userId !== null) {
                Cache::forget(ProfileNewsletterService::key($userId, $email));
            }
        } catch (Throwable $exception) {
            // It expires by itself in a day at most
            Log::warning('Newsletter: what was remembered of a subscription could not be forgotten', ['exception' => $exception::class]);
        }
    }
}
