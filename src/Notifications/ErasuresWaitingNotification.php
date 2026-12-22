<?php

declare(strict_types=1);

namespace Modules\Newsletter\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Filament\Pages\NewsletterSettingsPage;
use Modules\Newsletter\NewsletterServiceProvider;

/**
 * The provider still keeps people whose data was erased here. It carries how many and the kind of
 * failure, never whose they are.
 */
final class ErasuresWaitingNotification extends Notification implements HasMailCategory, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $waiting,
        public readonly ConnectionFailure $failure,
    ) {}

    public function mailCategory(): string
    {
        return NewsletterServiceProvider::MAIL_ERASURES_WAITING;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = is_string($notifiable->name ?? null) ? $notifiable->name : '';

        return LiteralMailLine::greeting(new MailMessage, 'newsletter::messages.provider_down.mail.greeting', ['name' => $name])
            ->subject($this->title())
            ->line(trans_choice('newsletter::messages.erasures.mail.body', $this->waiting, ['count' => $this->waiting]))
            ->line($this->reason())
            ->line(__('newsletter::messages.erasures.mail.hint'))
            ->action(__('newsletter::messages.provider_down.mail.action'), $this->url(absolute: true));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->title(),
            url: $this->url(absolute: false),
            body: $this->reason(),
            icon: 'mail',
        );
    }

    private function title(): string
    {
        return trans_choice('newsletter::messages.erasures.notice', $this->waiting, ['count' => $this->waiting]);
    }

    private function reason(): string
    {
        return __('newsletter::messages.settings.failures.'.$this->failure->value);
    }

    private function url(bool $absolute): string
    {
        return NewsletterSettingsPage::getUrl(isAbsolute: $absolute, panel: 'admin');
    }
}
