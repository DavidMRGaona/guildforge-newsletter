<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\PersonalData\SubscriptionPersonalDataSource;
use Modules\Newsletter\Infrastructure\Registration\RegistrationChoices;
use Modules\Newsletter\Infrastructure\Support\AccountSubscriberName;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

/**
 * What the privacy policy says of the newsletter (newsletter#47), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use ConfiguresNewsletter;

    protected ?string $moduleName = 'newsletter';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('newsletter', $policy->ownTextModules);
        $this->assertNotContains('newsletter', $policy->reserveModules);
        $this->assertNotContains('newsletter', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Boletín</h3>', 'envío del boletín (si está suscrito)', 'envío de correo y envío del boletín'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    public function test_the_periods_are_the_ones_the_code_uses(): void
    {
        $use = $this->policyPieces()->uses[0];

        $this->assertStringContainsString('durante '.RegistrationChoices::DAYS_KEPT.' días como máximo.', $use->data);
        $this->assertStringContainsString('Después, durante '.PendingErasures::DAYS_KEPT_ONCE_DONE.' días, guardamos una huella', $use->retention);
        $this->assertStringContainsString(RetentionLabel::DeletionGrace->token(), $use->retention);
    }

    /**
     * «Si se suscribe desde su cuenta o al registrarse, el nombre es su nombre público. Si no tiene, solo se
     * envía su correo.» What is really sent, by every way of joining: AccountNameNeverShownTest.
     */
    public function test_the_name_sent_is_the_public_one_as_the_policy_says(): void
    {
        $this->assertStringContainsString('Si se suscribe desde su cuenta o al registrarse, el nombre es su nombre público. Si no tiene, solo se envía su correo.', $this->policyPieces()->uses[0]->data);

        // Only the address is needed: the name is optional
        $this->assertSame('No. Si no nos da su correo, no recibirá el boletín.', $this->policyPieces()->uses[0]->mandatory);

        $account = UserModel::factory()->make(['name' => 'Ana Ejemplo Apellido', 'display_name' => 'Ana']);
        $this->assertSame('Ana', AccountSubscriberName::of($account));
        $this->assertNull(AccountSubscriberName::of($account->fill(['display_name' => null])));
    }

    /**
     * «Con su cuenta solo se borra la dirección verificada que tenga en ella»
     */
    public function test_only_the_verified_address_of_an_account_is_deleted_as_the_policy_says(): void
    {
        $this->assertStringContainsString('Con su cuenta solo se borra la dirección verificada que tenga en ella.', $this->policyPieces()->uses[0]->retention);
        Http::preventStrayRequests();
        Queue::fake();
        $this->configureNewsletter();
        $source = $this->app->make(SubscriptionPersonalDataSource::class);
        $user = UserModel::factory()->create();

        $source->eraseFor(PersonalDataSubject::forAccount((string) $user->id));
        $this->assertDatabaseCount('newsletter_pending_erasures', 0);

        $source->eraseFor(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.test'));
        $this->assertDatabaseCount('newsletter_pending_erasures', 1);

        // «un identificador de su correo cifrado», and a print that is not that identifier
        $kept = json_encode(DB::table('newsletter_pending_erasures')->sole(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ana@example.test', $kept);
        $this->assertStringNotContainsString(md5('ana@example.test'), $kept);

        // «o pídanos que la borremos»: an address with no account
        $source->eraseFor(PersonalDataSubject::forEmail('otra@example.test'));
        $this->assertDatabaseCount('newsletter_pending_erasures', 2);
    }

    /**
     * The provider that sends it works for the association, and may be outside the EEA.
     */
    public function test_the_provider_is_among_the_recipients_and_the_transfers(): void
    {
        $said = [];

        foreach ($this->policyPieces()->listItems as $item) {
            $said[$item->slot->value][] = $item->text;
        }

        $this->assertEquals([
            PolicyListSlot::Processors->value => ['envío del boletín (si está suscrito)'],
            PolicyListSlot::OutsideEeaProviders->value => ['envío del boletín'],
        ], $said);
    }
}
