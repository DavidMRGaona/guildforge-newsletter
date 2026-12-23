<?php

declare(strict_types=1);

return [
    'label' => 'Suscripción al boletín',

    'categories' => [
        'subscription' => 'Correo electrónico y nombre de quien se suscribe al boletín, y el estado de su suscripción',
        'subscription_purpose' => 'Enviar el boletín con las novedades de la asociación. La lista está en Mailchimp, que manda los correos',
        'provider' => 'Lo que anota Mailchimp: IP, ubicación aproximada, idioma, aperturas, clics, etiquetas, grupos y notas',
        'provider_purpose' => 'Demostrar el consentimiento y saber si los correos llegan y se leen',
    ],

    'registration_choice' => [
        'label' => 'Boletín pedido al registrarse',
        'category' => 'Que la cuenta marcó la casilla del boletín al registrarse, y cuándo',
        'purpose' => 'Pedir la suscripción cuando la persona verifique su email. Se borra entonces, o a los :days días',
        'asked_at' => 'Casilla marcada',
    ],

    'values' => [
        'none' => 'No consta',
        'yes' => 'Sí',
        'no' => 'No',
        'unnamed_group' => 'Un grupo sin nombre',
    ],

    'records' => [
        'subscription' => 'Suscripción al boletín',
        'fields' => 'Datos de la suscripción',
        'groups' => 'Etiquetas y grupos',
        'permissions' => 'Permisos de contacto',
        'note' => 'Nota de la asociación',
    ],

    'fields' => [
        'list' => 'Lista',
        'status' => 'Estado',
        'activity' => 'Actividad',
        'tags' => 'Etiquetas',
        'groups' => 'Grupos',
        'date' => 'Fecha',
        'note' => 'Nota',
        'numbered' => 'Campo :name',
    ],

    'activity_cut' => 'Hay más actividad de la que cabe en esta copia: están las primeras :count anotaciones que da Mailchimp',

    'facts' => [
        'email' => 'Correo electrónico',
        'unsubscribe_reason' => 'Motivo de la baja',
        'signup_ip' => 'IP desde la que se pidió el alta',
        'signup_at' => 'Alta pedida',
        'confirmation_ip' => 'IP desde la que se confirmó',
        'confirmed_at' => 'Alta confirmada',
        'changed_at' => 'Último cambio',
        'language' => 'Idioma',
        'email_type' => 'Formato de los correos',
        'added_at' => 'Añadida a la lista',
        'phone_changed_at' => 'Último cambio en los SMS',
        'one_to_one' => 'Acepta mensajes personales',
        'email_client' => 'Programa de correo',
        'source' => 'Origen del alta',
        'phone' => 'Teléfono',
        'phone_status' => 'Suscripción por SMS',
        'country' => 'País aproximado',
        'region' => 'Región aproximada',
        'timezone' => 'Zona horaria',
        'latitude' => 'Latitud aproximada',
        'longitude' => 'Longitud aproximada',
        'open_rate' => 'Correos abiertos',
        'click_rate' => 'Correos con clic',
        'rating' => 'Valoración de Mailchimp (de 1 a 5)',
        'vip' => 'Marcada como VIP',
        'orders' => 'Pedidos',
        'orders_total' => 'Importe de los pedidos',
    ],

    'statuses' => [
        'subscribed' => 'Suscrita',
        'pending' => 'Pendiente de confirmar',
        'unsubscribed' => 'De baja',
        'cleaned' => 'Los correos no llegan a esta dirección',
        'archived' => 'Archivada',
        'transactional' => 'Sin suscripción',
        'other' => 'Otro estado: :value',
    ],

    'phone_statuses' => [
        'subscribed' => 'Suscrita',
        'pending' => 'Pendiente de confirmar',
        'unsubscribed' => 'De baja',
        'nonsubscribed' => 'Sin suscripción',
        'other' => 'Otro estado: :value',
    ],

    'email_types' => [
        'html' => 'Con formato',
        'text' => 'Solo texto',
        'other' => ':value',
    ],

    'bounces' => [
        'hard' => 'Definitiva',
        'soft' => 'Temporal',
        'other' => ':value',
    ],

    'activities' => [
        'open' => 'Correo abierto',
        'click' => 'Clic en un correo',
        'sent' => 'Correo enviado',
        'bounce' => 'Correo devuelto',
        'unsub' => 'Baja del boletín',
        'conversation' => 'Mensaje',
        'marketing_permission' => 'Cambio en los permisos de contacto',
        'signup' => 'Alta',
        'generic_signup' => 'Alta',
        'website_signup' => 'Alta desde la web',
        'landing_page_signup' => 'Alta desde una página de Mailchimp',
        'squatter_signup' => 'Alta desde una página de Mailchimp',
        'ecommerce_signup' => 'Alta desde una tienda',
        'order' => 'Pedido',
        'event' => 'Evento',
        'web_engagement' => 'Visita a la web',
        'survey_response' => 'Respuesta a una encuesta',
        'postcard_sent' => 'Postal enviada',
        'sms_bulk_sent' => 'SMS enviado',
        'whatsapp_bulk_sent' => 'WhatsApp enviado',
        'whatsapp_delivered' => 'WhatsApp entregado',
        'inbox_thread' => 'Conversación',
        'qbo_payment_link' => 'Enlace de pago',
        'video_call_transcripts' => 'Transcripción de una videollamada',
        'other' => 'Otra actividad: :value',
    ],

    'activity_details' => [
        'campaign' => 'Correo',
        'link' => 'Enlace',
        'bounce' => 'Tipo de devolución',
        'reason' => 'Motivo',
        'permission' => 'Permiso',
        'origin' => 'Origen',
        'store' => 'Tienda',
        'order' => 'Número de pedido',
        'total' => 'Importe',
        'event' => 'Evento',
        'survey' => 'Encuesta',
        'message' => 'Mensaje',
    ],
];
