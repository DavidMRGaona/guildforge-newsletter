<?php

declare(strict_types=1);

namespace Modules\Newsletter\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Newsletter\Domain\Enums\SubscriptionPlacement;
use Modules\Newsletter\Http\SubscribeFormProps;

/**
 * The subscription form. `website` is a trap field people never see: whoever sends anything in it
 * (text, a list…) is answered as everybody else, nothing is validated and nothing is sent.
 */
final class SubscribeRequest extends FormRequest
{
    public const string TRAP_FIELD = 'website';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'name' => ['nullable', 'string', 'max:'.SubscribeFormProps::NAME_MAX_LENGTH],
            'consent' => ['accepted'],
            'placement' => ['nullable', 'string', 'in:'.implode(',', SubscriptionPlacement::sentByTheForm())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'consent.accepted' => (string) __('newsletter::messages.subscribe.errors.consent'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'email' => (string) __('newsletter::messages.subscribe.fields.email'),
            'name' => (string) __('newsletter::messages.subscribe.fields.name'),
        ];
    }

    /**
     * The placement is only counted: one nobody offers never costs a person their subscription, it
     * is counted as `other`.
     */
    protected function prepareForValidation(): void
    {
        $placement = $this->input('placement');

        if ($placement !== null && ! (is_string($placement) && in_array($placement, SubscriptionPlacement::sentByTheForm(), true))) {
            $this->merge(['placement' => null]);
        }
    }

    /**
     * A trapped request is not validated: the controller answers it like any other.
     */
    public function validateResolved(): void
    {
        if ($this->isTrapped()) {
            return;
        }

        parent::validateResolved();
    }

    public function isTrapped(): bool
    {
        return $this->filled(self::TRAP_FIELD);
    }

    public function placement(): SubscriptionPlacement
    {
        return SubscriptionPlacement::fromForm($this->input('placement'));
    }

    public function subscriberEmail(): string
    {
        return trim((string) $this->validated('email'));
    }

    public function subscriberName(): ?string
    {
        $name = trim((string) $this->validated('name', ''));

        return $name === '' ? null : $name;
    }
}
