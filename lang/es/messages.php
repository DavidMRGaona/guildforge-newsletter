<?php

declare(strict_types=1);

return [
    'title' => 'Boletín',

    'permissions' => [
        'configure' => 'Configurar el boletín',
    ],

    'settings' => [
        'navigation' => 'Boletín',
        'title' => 'Boletín',
        'save' => 'Guardar',
        'test_connection' => 'Probar conexión',

        'connection' => 'Conexión con Mailchimp',
        'connection_description' => 'La web no guarda suscriptores: cada alta va a la lista de Mailchimp, que manda el correo de confirmación. Las campañas se siguen preparando en Mailchimp.',
        'consent' => 'Consentimiento',
        'consent_description' => 'Lo que acepta quien se suscribe desde la web.',

        'fields' => [
            'provider' => 'Proveedor',
            'api_key' => 'Clave de API',
            'server' => 'Servidor',
            'list' => 'Lista',
            'consent_text' => 'Texto del consentimiento',
            'privacy_url' => 'Enlace a la política de privacidad',
        ],

        'helpers' => [
            'api_key' => 'Se crea en Mailchimp, en Profile → Extras → API keys.',
            'api_key_stored' => 'Hay una clave guardada, que no se vuelve a mostrar. Déjalo vacío para conservarla o escribe otra para cambiarla.',
            'server' => 'Sale de la clave: lo que va tras el último guion.',
            'list' => 'Pulsa "Probar conexión" para cargar las listas de la cuenta.',
            'list_changed' => 'La copia y el borrado de los datos de una persona solo miran la lista guardada aquí. Si cambias de lista, quien siga en la anterior queda fuera: bórrala o vacíala en Mailchimp.',
            'consent_text' => 'Acompaña a la casilla que hay que marcar para suscribirse.',
            'privacy_url' => 'Una dirección completa (https://…) o una ruta de esta web (/privacidad).',
        ],

        'consent_default' => 'Quiero recibir el boletín por correo. Puedo darme de baja en cualquier momento desde el enlace de cada envío.',

        'errors' => [
            'api_key_required' => 'Escribe la clave de API.',
            'api_key_malformed' => 'No parece una clave de Mailchimp: termina en un guion y el servidor (por ejemplo, -us21).',
            'privacy_url' => 'Escribe una dirección que empiece por https:// o una ruta de esta web que empiece por /.',
        ],

        'last_check' => [
            'never' => 'La conexión todavía no se ha comprobado',
            'never_description' => 'El boletín no aparece en la web hasta que se guarden los ajustes con una conexión correcta.',
            'ok' => 'Conexión correcta (comprobada el :date)',
            'failed' => 'La última comprobación falló (:date)',
            'ok_description' => 'La conexión se vuelve a comprobar cada día.',
            'failed_hidden' => 'El boletín está oculto en la web mientras la conexión no funcione. Se vuelve a comprobar cada 30 minutos y al guardar los ajustes.',
            'refused_streak' => 'Mailchimp ha rechazado o fallado :count altas seguidas',
            'refused_streak_description' => 'La conexión funciona, así que el boletín sigue visible. Revisa los campos obligatorios de la audiencia en Mailchimp.',
        ],

        'failures' => [
            'unreachable' => 'Mailchimp no responde. Inténtalo de nuevo en unos minutos.',
            'invalid_api_key' => 'Mailchimp no acepta la clave de API.',
            'list_not_found' => 'Falta elegir la lista o ya no existe en la cuenta.',
            'request_failed' => 'Mailchimp ha rechazado la petición.',
            'not_configured' => 'Faltan la clave de API o la lista.',
            'unreadable_record' => 'Cambió la clave de la aplicación y la web ya no puede decir a quién hay que borrar. Los ajustes del boletín explican qué hacer.',
            'impersonation' => 'No se llama a Mailchimp mientras impersonas a otra cuenta.',
        ],

        'notifications' => [
            'connected' => 'Conexión correcta',
            'choose_list' => 'Elige la lista y guarda.',
            'not_connected' => 'No se ha podido conectar',
            'saved' => 'Ajustes guardados',
            'saved_available' => 'La conexión funciona: el boletín ya puede aparecer en la web.',
            'saved_unavailable' => 'Ajustes guardados sin conexión',
            'hidden_until_connected' => 'El boletín no aparece en la web hasta que la conexión funcione.',
        ],
    ],

    'provider_down' => [
        'section' => 'Boletín',
        'label' => 'Aviso de que Mailchimp ha dejado de funcionar',
        'description' => 'Aviso, para quien configura el boletín, cuando Mailchimp deja de aceptar la clave o la lista y el boletín se oculta de la web.',
        'notice' => 'El boletín está oculto: la conexión con Mailchimp ha fallado',
        'mail' => [
            'subject' => 'El boletín está oculto: la conexión con Mailchimp ha fallado',
            'greeting' => 'Hola, :name',
            'body' => 'La comprobación de la conexión con Mailchimp ha fallado y el boletín ya no aparece en la web.',
            'hint' => 'Revisa la clave y la lista en los ajustes del boletín y guárdalos: si la conexión funciona, el boletín vuelve a aparecer. También se vuelve a comprobar cada 30 minutos mientras está oculto.',
            'action' => 'Abrir los ajustes del boletín',
        ],
        'refused_sign_ups' => [
            'notice' => 'Mailchimp rechaza las altas del boletín',
            'reason' => 'Mailchimp rechaza las altas aunque la conexión funciona: revisa los campos obligatorios de la audiencia.',
            'mail' => [
                'subject' => 'Mailchimp rechaza las altas del boletín',
                'body' => 'La conexión con Mailchimp funciona, pero ya van varias altas seguidas rechazadas. El boletín sigue visible en la web.',
                'hint' => 'Suele pasar cuando la lista de Mailchimp tiene campos obligatorios (en la audiencia) que el formulario no pide. Revisa esos campos en Mailchimp y haz una alta de prueba.',
            ],
        ],
    ],

    'erasures' => [
        'label' => 'Personas por borrar en Mailchimp',
        'description' => 'Aviso, para quien configura el boletín, cuando no se consigue borrar de Mailchimp a quien ha pedido que se borren sus datos.',
        'mandatory_reason' => 'Hay datos de una persona que ya deberían estar borrados.',
        'notice' => '{1} Queda :count persona por borrar en Mailchimp|[2,*] Quedan :count personas por borrar en Mailchimp',
        'mail' => [
            'body' => '{1} Se han borrado los datos de :count persona en la web, pero Mailchimp todavía la guarda en la lista del boletín.|[2,*] Se han borrado los datos de :count personas en la web, pero Mailchimp todavía las guarda en la lista del boletín.',
            'hint' => 'La web lo intenta cada hora. Si no se resuelve solo, revisa la clave y la lista en los ajustes del boletín.',
        ],
        // The keys are the values of the core's ModuleRemoval
        'removal' => [
            'disable' => '{1} Queda :count persona por borrar en Mailchimp. Mientras el módulo esté deshabilitado, la web no la borrará ni avisará de que sigue pendiente. Volverá a intentarlo cuando lo habilites de nuevo.|[2,*] Quedan :count personas por borrar en Mailchimp. Mientras el módulo esté deshabilitado, la web no las borrará ni avisará de que siguen pendientes. Volverá a intentarlo cuando lo habilites de nuevo.',
            'uninstall_keeping_data' => '{1} Queda :count persona por borrar en Mailchimp. Seguirá anotada, pero la web no volverá a intentarlo hasta que instales y habilites otra vez el módulo. Si no piensas hacerlo, cancela, habilítalo y mira en Sistema, Configuración, Boletín qué falta para borrarla.|[2,*] Quedan :count personas por borrar en Mailchimp. Seguirán anotadas, pero la web no volverá a intentarlo hasta que instales y habilites otra vez el módulo. Si no piensas hacerlo, cancela, habilítalo y mira en Sistema, Configuración, Boletín qué falta para borrarlas.',
            'uninstall_deleting_data' => '{1} Queda :count persona por borrar en Mailchimp. Si borras los datos del módulo, se pierde esa anotación y la web ya no volverá a intentarlo. Para evitarlo, cancela, habilita el módulo y mira en Sistema, Configuración, Boletín qué falta para borrarla. Si ya no usas Mailchimp, borra allí todas las audiencias que hayas usado con la web.|[2,*] Quedan :count personas por borrar en Mailchimp. Si borras los datos del módulo, se pierden esas anotaciones y la web ya no volverá a intentarlo. Para evitarlo, cancela, habilita el módulo y mira en Sistema, Configuración, Boletín qué falta para borrarlas. Si ya no usas Mailchimp, borra allí todas las audiencias que hayas usado con la web.',
        ],
        'panel' => [
            'heading' => '{1} Queda :count persona por borrar en Mailchimp|[2,*] Quedan :count personas por borrar en Mailchimp',
            'since' => 'Sus datos ya se han borrado en la web. La más antigua espera desde el :date. La web lo intenta cada hora.',
            'reason' => 'Último intento: :reason',
            'unreadable_heading' => '{1} Hay :count persona que la web no puede borrar ahora|[2,*] Hay :count personas que la web no puede borrar ahora',
            'unreadable_on' => 'el :from',
            'unreadable_between' => 'entre el :from y el :until',
            'unreadable_body' => '{1} Cambió la clave de la aplicación y la web ya no puede decir quién es. Si quien lleva el servidor conserva la clave anterior, puede añadirla y la web lo intentará otra vez. Si no, hay que encontrarla y borrarla a mano en Mailchimp. Sus datos se borraron de la web :when. Identificador de la audiencia: :lists. La ayuda de esta página explica cómo buscarla. No pulses "Ya la he borrado a mano" sin haberla encontrado.|[2,*] Cambió la clave de la aplicación y la web ya no puede decir quiénes son. Si quien lleva el servidor conserva la clave anterior, puede añadirla y la web lo intentará otra vez. Si no, hay que encontrarlas y borrarlas a mano en Mailchimp. Sus datos se borraron de la web :when. Identificador de la audiencia: :lists. La ayuda de esta página explica cómo buscarlas. No pulses "Ya las he borrado a mano" sin haberlas encontrado a todas.',
            'unreadable_button' => '{1} Ya la he borrado a mano|[0,*] Ya las he borrado a mano',
            'unreadable_dialog_heading' => '{1} ¿Has borrado a mano a :count persona?|[0,*] ¿Has borrado a mano a :count personas?',
            'unreadable_dialog_description' => '{1} La web dejará de contarla como pendiente y no podrá volver a intentarlo, aunque aparezca la clave anterior. Si no la has encontrado, cancela y seguirá pendiente. Las demás personas pendientes siguen igual.|[0,*] La web dejará de contarlas como pendientes y no podrá volver a intentarlo, aunque aparezca la clave anterior. Si te falta alguna por encontrar, cancela y seguirán pendientes. Las demás personas pendientes siguen igual.',
            'retry' => 'Reintentar ahora',
            'retrying' => 'Se está intentando otra vez',
            'retrying_body' => 'Vuelve a abrir la página en unos minutos para ver si queda alguien.',
            'give_up' => 'Dar por borradas',
            'give_up_heading' => '{1} Dar por borrada a :count persona|[0,*] Dar por borradas a :count personas',
            'give_up_description' => 'La web dejará de intentar borrarlas y no podrá volver a hacerlo. Úsalo solo si ya no están en Mailchimp, por ejemplo porque la cuenta o la lista ya no existen. Si llega alguna más mientras tanto, seguirá pendiente.',
            'give_up_confirmation' => 'He comprobado que ya no están en Mailchimp',
            'gave_up' => '{0} No había ninguna que dar por borrada|{1} Se ha dado por borrada :count persona|[2,*] Se han dado por borradas :count personas',
        ],
    ],

    'block' => [
        'label' => 'Suscripción al boletín',
        'button_default' => 'Suscribirme',
        'fields' => [
            'intro' => 'Texto de presentación',
            'button_label' => 'Texto del botón',
            'show_name' => 'Pedir el nombre',
        ],
        'helpers' => [
            'intro' => 'Una frase sobre el boletín, encima del formulario. Opcional.',
            'show_name' => 'Añade un campo opcional para el nombre.',
        ],
    ],

    'subscribe' => [
        'page_title' => 'Boletín',
        'page_description' => 'Suscríbete al boletín de la asociación y recibe las novedades por correo.',
        'check_your_email' => 'Revisa tu correo: te hemos enviado un enlace para confirmar la suscripción.',
        'fields' => [
            'email' => 'correo electrónico',
            'name' => 'nombre',
        ],
        'errors' => [
            'consent' => 'Marca la casilla para aceptar recibir el boletín.',
            'too_many_attempts' => 'Has hecho demasiados intentos. Espera unos minutos y vuelve a probar.',
        ],
    ],

    'registration' => [
        'label' => 'Quiero recibir el boletín',
        'description' => 'Cuando verifiques tu email te enviaremos otro correo para confirmar la suscripción. Puedes darte de baja cuando quieras.',
    ],

    'profile' => [
        'errors' => [
            'verify_email' => 'Verifica el correo de tu cuenta para gestionar la suscripción.',
            'too_many_attempts' => 'Has hecho demasiados intentos. Espera unos minutos y vuelve a probar.',
        ],
    ],
];
