<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the newsletter (newsletter#47). In Spanish and written here, as the policy
 * is only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * The periods are those of RegistrationChoices::DAYS_KEPT and PendingErasures::DAYS_KEPT_ONCE_DONE. Whoever
 * changes what is sent to the provider, or when it goes, goes over these texts too.
 */
final class NewsletterPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'newsletter.subscription',
                title: 'Boletín',
                data: 'Su correo electrónico y, si nos lo da, su nombre, para enviarle el boletín con las novedades de la asociación. Si se suscribe desde su cuenta o al registrarse, el nombre es su nombre público. Si no tiene, solo se envía su correo. El proveedor del envío anota además su dirección IP, su ubicación aproximada, su idioma, el programa de correo que usa, qué correos abre, en qué enlaces pulsa y, si lo da, el motivo de su baja, para demostrar su consentimiento y saber si los correos llegan y se leen. La asociación puede añadir allí etiquetas, grupos, notas y otros datos suyos, como su teléfono. No recibe el boletín hasta que confirma la suscripción desde el correo que le llega. Si marca la casilla del boletín al registrarse, solo pedimos su suscripción cuando verifica su correo. Hasta entonces solo guardamos que la marcó y cuándo, durante 30 días como máximo.',
                legalBasis: 'Su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera.',
                legalBases: [PersonalDataLegalBasis::Consent],
                mandatory: 'No. Si no nos da su correo, no recibirá el boletín.',
                retention: 'Hasta que se dé de baja del boletín o retire su consentimiento. Al darse de baja, el proveedor guarda su dirección marcada como baja para no volver a escribirle, y la borra del todo cuando se suprimen sus datos. Si da de baja su cuenta, puede seguir recibiéndolo durante el plazo de gracia ({{plazo_baja}}), hasta que la cuenta se anonimiza. Con su cuenta solo se borra la dirección verificada que tenga en ella. Si se suscribió con otra, dese de baja con el enlace que lleva cada boletín o pídanos que la borremos. Mientras el proveedor termina de borrar sus datos, guardamos un identificador de su correo cifrado. Después, durante 30 días, guardamos una huella que no permite recuperar el correo, para no volver a apuntarle por error.',
            ),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Processors, 'envío del boletín (si está suscrito)'),
            new PolicyListItemDTO(PolicyListSlot::OutsideEeaProviders, 'envío del boletín'),
        ];
    }
}
