<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Privacy;

use App\Application\SiteBlocks\DTOs\ResolvedSiteBlockDTO;
use App\Application\SiteBlocks\Services\SiteBlockRendererInterface;
use App\Domain\Events\RegistrationFieldsSubmitted;
use App\Domain\Events\UserEmailVerified;
use App\Domain\SiteBlocks\SiteBlockPlacement;
use App\Http\Middleware\EnsurePublicNameIsChosen;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Newsletter\Infrastructure\Registration\SubscribeAfterRegistration;
use Modules\Newsletter\Infrastructure\Registration\SubscribeOnceVerified;
use Modules\Newsletter\Tests\Support\ConfiguresNewsletter;
use Modules\Newsletter\Tests\Support\FakeMailchimp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The account name is only for the team (#49): the provider gets the public name of the account, and
 * no name at all when it has none, whichever way the person joins. Whoever writes a name in the form
 * gives it, so it goes as they wrote it.
 */
final class AccountNameNeverShownTest extends ModuleTestCase
{
    use ConfiguresNewsletter;

    private const string EMAIL = 'socia@example.com';

    private const string ACCOUNT_NAME = 'Nombre Secretísima Apellido';

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    private FakeMailchimp $mailchimp;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // The core asks for a public name before joining from the account; the module does not count on it
        $this->withoutMiddleware(EnsurePublicNameIsChosen::class);
        $this->mailchimp = FakeMailchimp::start();
        $this->configureNewsletter();
    }

    /**
     * @return array<string, array{?string, array<string, string>}>
     */
    public static function publicNames(): array
    {
        return [
            'none' => [null, []],
            'only blanks' => [" \u{A0}", []],
            'a public name' => [' Alias Público ', ['FNAME' => 'Alias Público']],
        ];
    }

    /**
     * @param  array<string, string>  $sent
     */
    #[DataProvider('publicNames')]
    public function test_joining_from_the_account_sends_the_public_name_or_none(?string $publicName, array $sent): void
    {
        $this->actingAs($this->person($publicName))->postJson('/perfil/boletin')->assertOk();

        $this->assertProviderGot($sent);
    }

    /**
     * @param  array<string, string>  $sent
     */
    #[DataProvider('publicNames')]
    public function test_joining_on_registering_sends_the_public_name_or_none(?string $publicName, array $sent): void
    {
        $person = $this->person($publicName, verified: false);
        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($person->id, ['newsletter.subscribe' => true]));
        $person->forceFill(['email_verified_at' => now()])->save();
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($person->id));

        $this->assertProviderGot($sent);
    }

    /**
     * The name is the one of the moment: whoever chose another one before verifying goes with that.
     */
    public function test_a_public_name_chosen_before_verifying_is_the_one_sent(): void
    {
        $person = $this->person(null, verified: false);
        $this->app->make(SubscribeAfterRegistration::class)->handle(new RegistrationFieldsSubmitted($person->id, ['newsletter.subscribe' => true]));
        $person->forceFill(['display_name' => 'Alias Nuevo', 'email_verified_at' => now()])->save();
        $this->app->make(SubscribeOnceVerified::class)->handle(new UserEmailVerified($person->id));

        $this->assertProviderGot(['FNAME' => 'Alias Nuevo']);
    }

    /**
     * Coming back is the only way an address already on the list is written again. The name it had there,
     * maybe the account's, goes.
     *
     * @param  array<string, string>  $sent
     */
    #[DataProvider('publicNames')]
    public function test_coming_back_to_the_list_leaves_the_public_name_or_none(?string $publicName, array $sent): void
    {
        $this->mailchimp->subscribe(self::EMAIL, ['status' => 'unsubscribed', 'merge_fields' => ['FNAME' => self::ACCOUNT_NAME, 'PHONE' => '600000000']]);

        $this->actingAs($this->person($publicName))->postJson('/perfil/boletin')->assertOk();

        $this->assertProviderGot(['FNAME' => $sent['FNAME'] ?? '']);
        $this->assertSame(
            ['FNAME' => $sent['FNAME'] ?? '', 'PHONE' => '600000000'],
            $this->mailchimp->lists[FakeMailchimp::LIST_ID][FakeMailchimp::hash(self::EMAIL)]['merge_fields'],
        );
    }

    public function test_whoever_is_already_on_the_list_is_left_as_they_are(): void
    {
        $this->mailchimp->subscribe(self::EMAIL, ['status' => 'subscribed', 'merge_fields' => ['FNAME' => 'Otro']]);

        $this->postJson('/newsletter', ['email' => self::EMAIL, 'name' => '', 'consent' => true, 'website' => ''])->assertOk();

        $this->assertSame(['FNAME' => 'Otro'], $this->mailchimp->lists[FakeMailchimp::LIST_ID][FakeMailchimp::hash(self::EMAIL)]['merge_fields']);
    }

    /**
     * @param  array<string, string>  $sent
     */
    #[DataProvider('publicNames')]
    public function test_the_form_never_offers_the_account_name_to_be_sent(?string $publicName, array $sent): void
    {
        $person = $this->person($publicName);
        $block = $this->app->make(SiteBlockRendererInterface::class)->resolveBlock('newsletter.subscribe', [], SiteBlockPlacement::Footer, $person);

        $this->assertInstanceOf(ResolvedSiteBlockDTO::class, $block);
        $this->assertSame($sent['FNAME'] ?? null, $block->props['name']);

        // As the browser sends it back, untouched
        $this->actingAs($person)->postJson('/newsletter', [
            'email' => $block->props['email'],
            'name' => $block->props['name'] ?? '',
            'consent' => true,
            'website' => '',
        ])->assertOk();

        $this->assertProviderGot($sent);
    }

    public function test_a_name_written_in_the_form_goes_as_it_was_written(): void
    {
        $this->postJson('/newsletter', ['email' => self::EMAIL, 'name' => 'Nombre Escrito', 'consent' => true, 'website' => ''])->assertOk();

        $this->assertProviderGot(['FNAME' => 'Nombre Escrito']);
    }

    /**
     * Nothing follows a change of the public name: what the provider has stays as it is until the
     * person joins again.
     */
    public function test_choosing_a_public_name_later_writes_nothing_to_the_provider(): void
    {
        $person = $this->person(null);
        $this->actingAs($person)->postJson('/perfil/boletin')->assertOk();
        $before = count($this->mailchimp->requests);

        $person->forceFill(['display_name' => 'Alias Nuevo'])->save();

        $this->assertCount($before, $this->mailchimp->requests);
    }

    private function person(?string $publicName, bool $verified = true): UserModel
    {
        return UserModel::factory()->create([
            'name' => self::ACCOUNT_NAME,
            'display_name' => $publicName,
            'email' => self::EMAIL,
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    /**
     * @param  array<string, string>  $mergeFields
     */
    private function assertProviderGot(array $mergeFields): void
    {
        $writes = [];

        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('Secret', $request->body());

            if ($request->method() === 'PUT') {
                $writes[] = $request->data()['merge_fields'] ?? [];
            }
        }

        $this->assertSame([$mergeFields], $writes);
    }
}
