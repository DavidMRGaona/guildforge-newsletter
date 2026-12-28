<?php

declare(strict_types=1);

namespace Modules\Newsletter\Filament\Pages;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Modules\Newsletter\Application\DTOs\ConnectionCheckResultDTO;
use Modules\Newsletter\Application\DTOs\NewsletterSettings;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\NewsletterProviderName;
use Modules\Newsletter\Domain\ValueObjects\ConnectionCheck;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Erasure\WaitingErasures;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\Services\ConnectionHealth;
use SensitiveParameter;

/**
 * «Sistema → Configuración → Boletín»: the Mailchimp connection and the consent text.
 *
 * The saved API key is never sent back to the browser: the field starts empty and leaving it
 * empty keeps the saved one. Saving always checks the connection and stores the answer; the
 * newsletter is only offered while that check went well (NewsletterAvailabilityInterface).
 *
 * @property Schema $form
 */
final class NewsletterSettingsPage extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;

    public const string PERMISSION = 'newsletter:newsletter.configure';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope-open';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 115;

    protected static ?string $slug = 'boletin';

    protected string $view = 'filament.pages.simple-settings';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    /**
     * The lists the account offered on the last «Probar conexión» (plus the saved one). Locked:
     * the list select only accepts these.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $lists = [];

    #[Locked]
    public bool $hasStoredKey = false;

    /**
     * The erasures the open dialog counts. Locked: the browser cannot add another one to them.
     *
     * @var list<string>
     */
    #[Locked]
    public array $erasuresToGiveUp = [];

    /** Read once per request: not public, so it never travels to the browser nor outlives the request */
    private ?WaitingErasures $erasures = null;

    public static function getNavigationLabel(): string
    {
        return __('newsletter::messages.settings.navigation');
    }

    public function getTitle(): string
    {
        return __('newsletter::messages.settings.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);

        $settings = $this->repository()->get();

        $this->hasStoredKey = $settings->apiKey instanceof MailchimpApiKey;
        $this->lists = $settings->listId === null ? [] : [$settings->listId => $settings->listName ?? $settings->listId];

        $this->form->fill([
            'provider' => $settings->provider->value,
            'api_key' => null,
            'server' => $settings->apiKey?->server(),
            'list_id' => $settings->listId,
            'consent_text' => $settings->consentText ?? __('newsletter::messages.settings.consent_default'),
            'privacy_url' => $settings->privacyUrl,
        ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([
            $this->knowledgeGuideAction('newsletter.panel.settings'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Callout::make(fn (): string => $this->lastCheckHeading())
                    ->description(fn (): string => $this->lastCheckDescription())
                    ->status(fn (): string => match ($this->repository()->get()->lastCheck?->ok()) {
                        true => 'success',
                        false => 'danger',
                        null => 'warning',
                    }),

                Callout::make(fn (): string => __('newsletter::messages.settings.last_check.refused_streak', ['count' => $this->refusedStreak()]))
                    ->description(__('newsletter::messages.settings.last_check.refused_streak_description'))
                    ->status('warning')
                    ->visible(fn (): bool => $this->refusedStreak() >= ConnectionHealth::FAILURES_BEFORE_REJECTION_NOTICE),

                Section::make(fn (): string => trans_choice('newsletter::messages.erasures.panel.heading', $this->erasures()->all->count(), ['count' => $this->erasures()->all->count()]))
                    ->description(fn (): string => $this->erasuresDescription())
                    ->icon('heroicon-o-exclamation-triangle')
                    ->iconColor('warning')
                    ->visible(fn (): bool => $this->erasures()->all->isNotEmpty())
                    ->schema([
                        Callout::make(fn (): string => $this->unreadableText('heading'))
                            ->description(fn (): string => $this->unreadableText('body'))
                            ->status('danger')
                            ->key('unreadable_erasures')
                            ->actions([$this->deletedByHandAction()])
                            ->visible(fn (): bool => $this->erasures()->unreadable->isNotEmpty())
                            ->columnSpanFull(),
                        Actions::make([
                            $this->retryErasuresAction(),
                            $this->giveUpErasuresAction(),
                        ])->columnSpanFull(),
                    ]),

                Section::make(__('newsletter::messages.settings.connection'))
                    ->description(__('newsletter::messages.settings.connection_description'))
                    ->schema([
                        Select::make('provider')
                            ->label(__('newsletter::messages.settings.fields.provider'))
                            ->options([NewsletterProviderName::Mailchimp->value => 'Mailchimp'])
                            ->default(NewsletterProviderName::Mailchimp->value)
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->required(),

                        TextInput::make('api_key')
                            ->label(__('newsletter::messages.settings.fields.api_key'))
                            ->helperText(fn (): string => $this->hasStoredKey
                                ? __('newsletter::messages.settings.helpers.api_key_stored')
                                : __('newsletter::messages.settings.helpers.api_key'))
                            ->password()
                            ->revealable(false)
                            ->autocomplete('new-password')
                            ->required(fn (): bool => ! $this->hasStoredKey)
                            ->maxLength(100)
                            ->rule(fn (): Closure => static function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void {
                                if (is_string($value) && trim($value) !== '' && ! MailchimpApiKey::isWellFormed($value)) {
                                    $fail(__('newsletter::messages.settings.errors.api_key_malformed'));
                                }
                            })
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Set $set, #[SensitiveParameter] ?string $state): void {
                                $set('server', $this->serverFor($state));
                            }),

                        TextInput::make('server')
                            ->label(__('newsletter::messages.settings.fields.server'))
                            ->helperText(__('newsletter::messages.settings.helpers.server'))
                            ->disabled()
                            ->dehydrated(false),

                        Select::make('list_id')
                            ->label(__('newsletter::messages.settings.fields.list'))
                            ->helperText(fn (): string => $this->listHelp())
                            ->options(fn (): array => $this->lists)
                            ->native(false)
                            ->live()
                            ->required(),

                        Actions::make([
                            Action::make('testConnection')
                                ->label(__('newsletter::messages.settings.test_connection'))
                                ->icon('heroicon-o-signal')
                                ->color('gray')
                                ->action(fn () => $this->testConnection()),
                        ])->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make(__('newsletter::messages.settings.consent'))
                    ->description(__('newsletter::messages.settings.consent_description'))
                    ->schema([
                        Textarea::make('consent_text')
                            ->label(__('newsletter::messages.settings.fields.consent_text'))
                            ->helperText(__('newsletter::messages.settings.helpers.consent_text'))
                            ->rows(3)
                            ->maxLength(500)
                            ->required(),

                        TextInput::make('privacy_url')
                            ->label(__('newsletter::messages.settings.fields.privacy_url'))
                            ->helperText(__('newsletter::messages.settings.helpers.privacy_url'))
                            ->maxLength(2048)
                            ->rule(fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && trim($value) !== '' && ! self::isSafeLink(trim($value))) {
                                    $fail(__('newsletter::messages.settings.errors.privacy_url'));
                                }
                            }),
                    ]),
            ])
            ->statePath('data');
    }

    /**
     * Tries again now, in the background: each one may take several requests to Mailchimp.
     */
    private function retryErasuresAction(): Action
    {
        return Action::make('retryErasures')
            ->label(__('newsletter::messages.erasures.panel.retry'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->action(function (): void {
                abort_unless(self::canAccess(), 403);

                Artisan::queue('newsletter:finish-erasures');

                Notification::make()
                    ->title(__('newsletter::messages.erasures.panel.retrying'))
                    ->body(__('newsletter::messages.erasures.panel.retrying_body'))
                    ->success()
                    ->send();
            });
    }

    /**
     * For when the site can no longer delete them (the account or the list is gone). The ones that
     * cannot be read have their own (deletedByHandAction()).
     */
    private function giveUpErasuresAction(): Action
    {
        return $this->countAsDeletedAction(
            Action::make('giveUpErasures')
                ->label(__('newsletter::messages.erasures.panel.give_up'))
                ->modalHeading(fn (): string => $this->givenUpText('give_up_heading'))
                ->modalDescription(__('newsletter::messages.erasures.panel.give_up_description')),
            static fn (WaitingErasures $erasures): Collection => $erasures->overdue,
            static fn (PendingErasures $erasures, array $ids): array => $erasures->giveUpOn($ids),
        );
    }

    /**
     * For the ones the callout tells whoever reads it to delete by hand, and only for them.
     */
    private function deletedByHandAction(): Action
    {
        return $this->countAsDeletedAction(
            Action::make('deletedByHand')
                ->label(fn (): string => $this->unreadableText('button'))
                ->modalHeading(fn (): string => $this->givenUpText('unreadable_dialog_heading'))
                ->modalDescription(fn (): string => $this->givenUpText('unreadable_dialog_description')),
            static fn (WaitingErasures $erasures): Collection => $erasures->unreadable,
            static fn (PendingErasures $erasures, array $ids): array => $erasures->giveUpOnUnreadable($ids),
        );
    }

    /**
     * It cannot be undone: the only thing that says whom to delete is forgotten. So it asks for the box,
     * and it reaches only the ones there were when the dialog opened, which are the ones it counts.
     *
     * @param  Closure(WaitingErasures): Collection<int, PendingErasureModel>  $which
     * @param  Closure(PendingErasures, list<string>): array<string, string>  $giveUp
     */
    private function countAsDeletedAction(Action $action, Closure $which, Closure $giveUp): Action
    {
        return $action
            ->icon('heroicon-o-check-circle')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $which($this->erasures())->isNotEmpty())
            ->requiresConfirmation()
            ->mountUsing(function (Schema $schema) use ($which): void {
                $this->erasuresToGiveUp = array_values($which($this->erasures())->map(static fn (PendingErasureModel $erasure): string => $erasure->id)->all());
                $schema->fill();
            })
            ->modalSubmitActionLabel(static fn (Action $action): string|Htmlable|null => $action->getLabel())
            ->schema([
                Checkbox::make('confirmation')
                    ->label(__('newsletter::messages.erasures.panel.give_up_confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function () use ($giveUp): void {
                abort_unless(self::canAccess(), 403);

                $reasons = $giveUp(app(PendingErasures::class), $this->erasuresToGiveUp);
                $this->erasuresToGiveUp = [];
                $this->erasures = null;

                if ($reasons !== []) {
                    // Id => reason: never whose they were, which nothing here knows
                    Log::warning('Newsletter: subscribers still to be deleted were counted as deleted from the panel', [
                        'actor_id' => (string) auth()->id(),
                        'erasures' => $reasons,
                    ]);
                }

                Notification::make()
                    ->title(trans_choice('newsletter::messages.erasures.panel.gave_up', count($reasons), ['count' => count($reasons)]))
                    ->success()
                    ->send();
            });
    }

    private function givenUpText(string $key): string
    {
        return trans_choice('newsletter::messages.erasures.panel.'.$key, count($this->erasuresToGiveUp), ['count' => count($this->erasuresToGiveUp)]);
    }

    private function erasures(): WaitingErasures
    {
        return $this->erasures ??= app(PendingErasures::class)->waiting();
    }

    /**
     * How many, between which days and on which lists: all that is left to look for them by hand.
     */
    private function unreadableText(string $part): string
    {
        $erasures = $this->erasures()->unreadable;
        $timezone = app(TimezoneServiceInterface::class);
        // The oldest first
        $days = collect([$erasures->first(), $erasures->last()])->filter()
            ->map(static fn (PendingErasureModel $erasure): string => $timezone->format($erasure->pending_since, 'd/m/Y'))
            ->unique();

        return trans_choice('newsletter::messages.erasures.panel.unreadable_'.$part, $erasures->count(), [
            'count' => $erasures->count(),
            'when' => __('newsletter::messages.erasures.panel.unreadable_'.($days->count() > 1 ? 'between' : 'on'), [
                'from' => (string) $days->first(),
                'until' => (string) $days->last(),
            ]),
            'lists' => $erasures->pluck('list_id')->unique()->implode(', '),
        ]);
    }

    private function erasuresDescription(): string
    {
        $since = $this->erasures()->all->first()?->pending_since;
        $failure = $this->erasures()->lastFailure();
        $text = __('newsletter::messages.erasures.panel.since', [
            'date' => $since instanceof DateTimeInterface ? app(TimezoneServiceInterface::class)->format($since) : '',
        ]);

        return $failure instanceof ConnectionFailure
            ? $text.' '.__('newsletter::messages.erasures.panel.reason', ['reason' => $this->failureText($failure)])
            : $text;
    }

    /**
     * Another list than the saved one: nobody on that one is exported nor erased any more.
     */
    private function listHelp(): string
    {
        $saved = $this->repository()->get()->listId;
        $chosen = $this->data['list_id'] ?? null;

        return $saved !== null && is_string($chosen) && $chosen !== '' && $chosen !== $saved
            ? __('newsletter::messages.settings.helpers.list_changed')
            : __('newsletter::messages.settings.helpers.list');
    }

    /**
     * «Probar conexión»: asks Mailchimp with what is typed (or the saved key) and loads the lists
     * of the account. Saves nothing.
     */
    public function testConnection(): void
    {
        // Livewire methods can be called without the page's own checks
        abort_unless(self::canAccess(), 403);

        $apiKey = $this->apiKeyToUse();
        $listId = $this->data['list_id'] ?? null;
        $result = $this->check($apiKey, is_string($listId) ? $listId : null);

        $this->data['server'] = $apiKey->server();

        if ($result->ok || ($result->failure === ConnectionFailure::ListNotFound && $result->lists !== [])) {
            Notification::make()
                ->title(__('newsletter::messages.settings.notifications.connected'))
                ->body($result->ok ? null : $this->text('newsletter::messages.settings.notifications.choose_list'))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('newsletter::messages.settings.notifications.not_connected'))
            ->body($this->failureText($result->failure))
            ->danger()
            ->send();
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $state = $this->form->getState();
        $apiKey = $this->apiKeyToUse();
        $stored = $this->repository()->get();
        $listId = is_string($state['list_id'] ?? null) ? $state['list_id'] : null;
        $result = $this->check($apiKey, $listId);

        $this->repository()->save(new NewsletterSettings(
            provider: NewsletterProviderName::tryFrom((string) ($state['provider'] ?? '')) ?? NewsletterProviderName::Mailchimp,
            apiKey: $apiKey,
            listId: $listId,
            listName: $listId === null ? null : ($this->lists[$listId] ?? ($stored->listId === $listId ? $stored->listName : null)),
            consentText: $this->trimmed($state['consent_text'] ?? null),
            privacyUrl: $this->trimmed($state['privacy_url'] ?? null),
            lastCheck: new ConnectionCheck(now()->toImmutable(), $result->failure),
            // Another list has another form: never the one of the list before
            signupUrl: $result->signupUrl ?? ($stored->listId === $listId ? $stored->signupUrl : null),
        ));

        $this->erasures = null;

        // The key goes back to an empty field: it is never shown again
        $this->hasStoredKey = true;
        $this->data['api_key'] = null;
        $this->data['server'] = $apiKey->server();

        if ($result->ok) {
            Notification::make()
                ->title(__('newsletter::messages.settings.notifications.saved'))
                ->body(__('newsletter::messages.settings.notifications.saved_available'))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('newsletter::messages.settings.notifications.saved_unavailable'))
            ->body($this->failureText($result->failure).' '.__('newsletter::messages.settings.notifications.hidden_until_connected'))
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('newsletter::messages.settings.save'))
                ->submit('save'),
        ];
    }

    /**
     * A full http(s) address or a path of this site. Never "javascript:", "data:" or "//host".
     */
    public static function isSafeLink(string $value): bool
    {
        if (str_starts_with($value, '/')) {
            return ! str_starts_with($value, '//') && ! str_contains($value, '\\') && preg_match('/\s/', $value) !== 1;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);

        return in_array(is_string($scheme) ? strtolower($scheme) : null, ['http', 'https'], true)
            && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * The typed key, or the saved one when the field is empty.
     *
     * @throws ValidationException when there is neither or the typed one is malformed
     */
    private function apiKeyToUse(): MailchimpApiKey
    {
        $typed = $this->data['api_key'] ?? null;
        $typed = is_string($typed) ? trim($typed) : '';

        if ($typed !== '') {
            if (! MailchimpApiKey::isWellFormed($typed)) {
                throw ValidationException::withMessages(['data.api_key' => __('newsletter::messages.settings.errors.api_key_malformed')]);
            }

            return MailchimpApiKey::fromString($typed);
        }

        return $this->repository()->get()->apiKey
            ?? throw ValidationException::withMessages(['data.api_key' => __('newsletter::messages.settings.errors.api_key_required')]);
    }

    private function check(MailchimpApiKey $apiKey, ?string $listId): ConnectionCheckResultDTO
    {
        $result = app(NewsletterProviderFactoryInterface::class)->mailchimp($apiKey, $listId)->checkConnection();

        if ($result->lists !== []) {
            $this->lists = $result->lists;
        }

        return $result;
    }

    private function serverFor(#[SensitiveParameter] ?string $typed): ?string
    {
        $typed = trim($typed ?? '');

        if ($typed !== '') {
            return MailchimpApiKey::isWellFormed($typed) ? MailchimpApiKey::fromString($typed)->server() : null;
        }

        return $this->repository()->get()->apiKey?->server();
    }

    /**
     * Failed sign-ups in a row (the count starts again when one goes through).
     */
    private function refusedStreak(): int
    {
        return app(SubscribeFailureCounterInterface::class)->current();
    }

    private function lastCheckHeading(): string
    {
        $check = $this->repository()->get()->lastCheck;

        if (! $check instanceof ConnectionCheck) {
            return __('newsletter::messages.settings.last_check.never');
        }

        $when = app(TimezoneServiceInterface::class)->format($check->checkedAt);

        return $check->ok()
            ? __('newsletter::messages.settings.last_check.ok', ['date' => $when])
            : __('newsletter::messages.settings.last_check.failed', ['date' => $when]);
    }

    private function lastCheckDescription(): string
    {
        $check = $this->repository()->get()->lastCheck;

        if (! $check instanceof ConnectionCheck) {
            return __('newsletter::messages.settings.last_check.never_description');
        }

        if ($check->ok()) {
            return __('newsletter::messages.settings.last_check.ok_description');
        }

        // Off because of the failed check: what failed, and when it comes back
        return $this->failureText($check->failure).' '.__('newsletter::messages.settings.last_check.failed_hidden');
    }

    private function failureText(?ConnectionFailure $failure): string
    {
        return __('newsletter::messages.settings.failures.'.($failure ?? ConnectionFailure::RequestFailed)->value);
    }

    private function repository(): NewsletterSettingsRepositoryInterface
    {
        return app(NewsletterSettingsRepositoryInterface::class);
    }

    private function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }

    private function trimmed(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
