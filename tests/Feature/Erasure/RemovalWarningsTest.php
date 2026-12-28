<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Erasure;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\ValueObjects\ModuleName;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Newsletter\NewsletterServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the core tells whoever turns the newsletter off or uninstalls it (core#1379). The provider is
 * never booted here, as happens with a module that is off.
 */
final class RemovalWarningsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'newsletter';

    protected function setUp(): void
    {
        parent::setUp();

        $this->discoverModules();
        $this->moduleManager()->enable(new ModuleName('newsletter'));
        $this->disableModule('newsletter');
        $this->assertNull($this->app->getProvider(NewsletterServiceProvider::class));
    }

    public function test_with_nobody_waiting_there_is_nothing_to_say(): void
    {
        $this->pending(done: true);

        foreach (ModuleRemoval::cases() as $removal) {
            $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask($removal));
        }
    }

    /**
     * @return iterable<string, array{ModuleRemoval, string, string}>
     */
    public static function removals(): iterable
    {
        yield 'turned off' => [
            ModuleRemoval::Disable,
            'Queda 1 persona por borrar en Mailchimp. Mientras el módulo esté deshabilitado, la web no la borrará ni avisará de que sigue pendiente. Volverá a intentarlo cuando lo habilites de nuevo.',
            'Quedan 3 personas por borrar en Mailchimp. Mientras el módulo esté deshabilitado, la web no las borrará ni avisará de que siguen pendientes. Volverá a intentarlo cuando lo habilites de nuevo.',
        ];
        yield 'uninstalled keeping its data' => [
            ModuleRemoval::UninstallKeepingData,
            'Queda 1 persona por borrar en Mailchimp. Seguirá anotada, pero la web no volverá a intentarlo hasta que instales y habilites otra vez el módulo. Si no piensas hacerlo, cancela, habilítalo y mira en Sistema, Configuración, Boletín qué falta para borrarla.',
            'Quedan 3 personas por borrar en Mailchimp. Seguirán anotadas, pero la web no volverá a intentarlo hasta que instales y habilites otra vez el módulo. Si no piensas hacerlo, cancela, habilítalo y mira en Sistema, Configuración, Boletín qué falta para borrarlas.',
        ];
        yield 'uninstalled deleting its data' => [
            ModuleRemoval::UninstallDeletingData,
            'Queda 1 persona por borrar en Mailchimp. Si borras los datos del módulo, se pierde esa anotación y la web ya no volverá a intentarlo. Para evitarlo, cancela, habilita el módulo y mira en Sistema, Configuración, Boletín qué falta para borrarla. Si ya no usas Mailchimp, borra allí todas las audiencias que hayas usado con la web.',
            'Quedan 3 personas por borrar en Mailchimp. Si borras los datos del módulo, se pierden esas anotaciones y la web ya no volverá a intentarlo. Para evitarlo, cancela, habilita el módulo y mira en Sistema, Configuración, Boletín qué falta para borrarlas. Si ya no usas Mailchimp, borra allí todas las audiencias que hayas usado con la web.',
        ];
    }

    #[DataProvider('removals')]
    public function test_it_says_how_many_wait_and_what_becomes_of_them(ModuleRemoval $removal, string $one, string $several): void
    {
        $this->pending();
        $this->pending(done: true);
        $this->assertEquals(ModuleRemovalWarningsDTO::of([$one]), $this->ask($removal));

        // One that can no longer be read still waits
        $this->pending(hash: 'another key');
        $this->pending();
        $this->assertEquals(ModuleRemovalWarningsDTO::of([$several]), $this->ask($removal));
    }

    public function test_it_says_it_in_english_too_and_whole(): void
    {
        $this->app->setLocale('en');
        $this->pending();
        $this->pending();

        foreach (ModuleRemoval::cases() as $removal) {
            $warnings = $this->ask($removal);

            $this->assertTrue($warnings->checked);
            $this->assertStringStartsWith('2 people still have to be deleted from Mailchimp. ', $warnings->texts[0]);
            $this->assertLessThan(ModuleRemovalWarningsDTO::MAX_LENGTH, mb_strlen($warnings->texts[0]));
        }
    }

    /** Never "nothing waits": the core says that nobody could check */
    public function test_when_they_cannot_be_counted_it_says_so(): void
    {
        Schema::drop('newsletter_pending_erasures');

        $this->assertFalse($this->ask(ModuleRemoval::Disable)->checked);
    }

    private function ask(ModuleRemoval $removal): ModuleRemovalWarningsDTO
    {
        $module = $this->findModule('newsletter');
        $this->assertInstanceOf(Module::class, $module);

        return $this->app->make(ModuleRemovalWarningsInterface::class)->of($module, $removal);
    }

    private function pending(bool $done = false, ?string $hash = null): void
    {
        DB::table('newsletter_pending_erasures')->insert([
            'id' => (string) Str::uuid7(),
            'list_id' => 'a1b2c3d4e5',
            'subscriber_hash' => $done ? null : $hash ?? Crypt::encryptString(md5(Str::random())),
            'fingerprint' => hash('sha256', Str::random()),
            'pending_since' => '2026-12-20 10:00:00',
            'asked_ms' => 1,
            'completed_at' => $done ? '2026-12-20 11:00:00' : null,
        ]);
    }
}
