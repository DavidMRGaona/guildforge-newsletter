<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Feature\Notifications;

use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Filament\Pages\NewsletterSettingsPage;
use Modules\Newsletter\Notifications\ErasuresWaitingNotification;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class ErasuresWaitingNotificationTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'newsletter';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel(pages: [NewsletterSettingsPage::class]);
    }

    public function test_the_category_cannot_be_turned_off_and_is_only_for_whoever_configures(): void
    {
        $category = $this->app->make(MailCategoryRegistryInterface::class)->find('newsletter.erasures-waiting');

        $this->assertNotNull($category);
        $this->assertTrue($category->isMandatory());
        $this->assertTrue($category->site);
        $this->assertNotNull($category->audience);
        $this->assertFalse(($category->audience)(UserModel::factory()->create()));
    }

    public function test_it_says_how_many_and_why_and_where_to_fix_it(): void
    {
        $notice = new ErasuresWaitingNotification(2, ConnectionFailure::InvalidApiKey);

        $this->assertContains(ShouldQueue::class, class_implements($notice));
        $this->assertSame(['mail', HasSiteNotification::CHANNEL], $notice->via(new UserModel));

        $bell = $notice->toSiteNotification(new UserModel);
        $this->assertSame('Quedan 2 personas por borrar en Mailchimp', $bell->title);
        $this->assertSame('Mailchimp no acepta la clave de API.', $bell->body);
        $this->assertStringContainsString('/boletin', $bell->url);

        $user = UserModel::factory()->make(['name' => 'Ana']);
        $mail = $notice->toMail($user);
        $html = (string) $mail->render();
        $this->assertSame($bell->title, $mail->subject);
        $this->assertStringContainsString('Hola, Ana', $html);
        $this->assertStringContainsString('todavía las guarda', $html);
        $this->assertSame('Queda 1 persona por borrar en Mailchimp', (new ErasuresWaitingNotification(1, ConnectionFailure::Unreachable))->toMail($user)->subject);
    }
}
