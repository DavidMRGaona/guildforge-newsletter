<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use Modules\Newsletter\Domain\Enums\SubscriptionPlacement;

/**
 * The usage events of the module (core#943). No property is ever the address, the name or the
 * subscriber hash. «Confirmed» does not exist on purpose: the confirmation happens on the
 * provider's page and the site never sees it.
 */
final class NewsletterUsageEvents
{
    public const string REQUESTED = 'newsletter.subscription.requested';

    public const string CANCELLED = 'newsletter.subscription.cancelled';

    /**
     * @return list<UsageEventDefinitionDTO>
     */
    public static function definitions(): array
    {
        return [
            new UsageEventDefinitionDTO(self::REQUESTED, 'Suscripción pedida al boletín', [
                'placement' => UsagePropertyDTO::choice(SubscriptionPlacement::class),
            ]),
            new UsageEventDefinitionDTO(self::CANCELLED, 'Baja del boletín desde el perfil'),
        ];
    }
}
