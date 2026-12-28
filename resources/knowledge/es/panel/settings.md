---
id: newsletter.panel.settings
title: Conectar el boletín con Mailchimp
summary: Cómo conectar la web con tu lista de Mailchimp, probar la conexión y qué hacer si se oculta, si rechaza altas o si queda alguien por borrar.
category: site-settings
audience: panel
order: 90
keywords: [boletín, newsletter, mailchimp, clave de api, api key, lista, audiencia, id de la lista, probar conexión, suscriptores, doble confirmación, consentimiento, el boletín no aparece, boletin oculto, mailchimp falla, mailchimp rechaza altas, borrar suscriptor, personas por borrar, datos personales, campos obligatorios, mailchim, nesletter]
related: [newsletter.site.subscribe]
conditions:
  permissions:
    all: ['newsletter:newsletter.configure']
---
La web no guarda suscriptores. Cada alta va a una lista (llamada **audiencia** en Mailchimp), que manda el correo de confirmación. Las campañas se siguen preparando y enviando desde Mailchimp. Aquí solo conectas la web con tu lista.

Hace falta el permiso **Configurar el boletín**, que se da a mano en el editor de roles (ningún rol lo tiene por defecto).

## Qué necesitas de Mailchimp

1. **Una clave de API.** En Mailchimp, abre tu perfil y ve a **Extras → API keys**. Crea una clave y cópiala. Acaba en un guion y el servidor, por ejemplo `-us21`: de ahí sale el servidor al que se conecta la web.
2. **Una audiencia (lista)** donde se apunte la gente. No tienes que copiar su identificador: la web carga las listas de tu cuenta y eliges una de un desplegable. Si quieres comprobar que es la correcta, el identificador está en los ajustes de la audiencia, en Mailchimp.

> [!IMPORTANT]
> Antes de conectar, mira los **campos obligatorios** de la audiencia en Mailchimp. El formulario de la web solo pide el correo y, si lo activas, el nombre. Si la audiencia exige otro campo, Mailchimp rechazará todas las altas.

## Conectar la web

1. En el menú lateral, abre **Sistema**, entra en **Configuración** y elige **Boletín**.
2. En **Conexión con Mailchimp**, pega la **Clave de API**. El campo **Servidor** se rellena solo, a partir de la clave.
3. Pulsa **Probar conexión**. Si la clave vale, se cargan las listas de tu cuenta. Probar no guarda nada.
4. Elige la **Lista** en el desplegable.
5. En **Consentimiento**, revisa el **Texto del consentimiento**, que va junto a la casilla que hay que marcar para suscribirse, y escribe el **Enlace a la política de privacidad**: una dirección completa (`https://…`) o una ruta de la web, como `/privacidad`.
6. Pulsa **Guardar**.

Al guardar, la web comprueba siempre la conexión y anota la fecha y el resultado. Los ajustes se guardan aunque la conexión falle, pero entonces el boletín no se ofrece en la web.

La clave se guarda cifrada y no se vuelve a mostrar. Para conservar la guardada, deja el campo vacío al guardar. Para cambiarla, escribe otra.

## Qué dice el aviso de arriba

- **La conexión todavía no se ha comprobado**: el boletín no aparece en la web hasta que guardes los ajustes con una conexión correcta.
- **Conexión correcta**: el boletín está disponible. Se vuelve a comprobar cada día.
- **La última comprobación falló**: el boletín está oculto en la web. Debajo se explica qué ha fallado.
- **Mailchimp ha rechazado o fallado varias altas seguidas**: la conexión funciona, así que el boletín sigue visible, pero algo impide dar de alta a la gente. Mira más abajo.

Los fallos que puede explicar son: Mailchimp no responde, no acepta la clave, falta elegir la lista o ya no existe, o ha rechazado la petición.

## Dónde se ofrece el boletín

Mientras la conexión funciona, el boletín aparece en estos sitios, y en ninguno cuando está oculto:

- **El bloque "Suscripción al boletín"**, que añades al pie (*Sitio web → Pie de página*), a una ventana emergente o a la página de enlaces, si la web la tiene. Sus ajustes son el **Texto de presentación**, el **Texto del botón** y **Pedir el nombre**. En el pie sale compacto, para que no pese más que las demás columnas: el correo y el botón van en la misma fila (en pantallas pequeñas, uno debajo del otro) y el consentimiento va en letra pequeña con el enlace a la política en la misma frase. En una ventana emergente y en la página de enlaces sale completo.
- **La página `/newsletter`.** Para enlazarla, crea un enlace a `/newsletter` en el menú público.
- **La sección "Boletín" de Ajustes de la cuenta** de cada persona y una casilla en el registro. Quien la marca entra en la lista cuando verifica su email, no antes. Si no lo verifica en 30 días, o el boletín está oculto cuando lo hace, tiene que pedirlo desde su cuenta.

## Si Mailchimp falla

Qué hace la web cuando algo va mal:

- **Se oculta el boletín.** Cuando una comprobación falla, desaparecen el bloque, la página, la sección de Ajustes de la cuenta y la casilla del registro. Si Mailchimp solo tarda en responder, no se oculta a la primera: hacen falta dos respuestas fallidas seguidas, separadas al menos diez minutos. Una clave rechazada o una lista que ya no existe lo ocultan a la primera.
- **Se avisa a quien configura el boletín**, una sola vez por caída, por la campana y por correo según las preferencias de cada persona (el aviso se llama "Aviso de que Mailchimp ha dejado de funcionar").
- **Vuelve solo.** La web comprueba la conexión cada día y, mientras el boletín está oculto, cada 30 minutos. En cuanto Mailchimp responde bien, el boletín reaparece sin que hagas nada. También puedes arreglar la clave o la lista y guardar los ajustes: si la conexión funciona, vuelve al momento. Al revés, si guardas mientras Mailchimp no responde, el boletín se oculta al momento: el guardado no espera confirmación.
- **Tres altas fallidas seguidas** piden una comprobación extra, pero nunca ocultan el boletín por sí solas.

> [!TIP]
> Si la clave se ha revocado o la lista se ha borrado en Mailchimp, el boletín seguirá oculto hasta que guardes una clave y una lista válidas.

## Si Mailchimp rechaza las altas

Si la conexión funciona pero llegan varias altas seguidas rechazadas, la página muestra el aviso **Mailchimp ha rechazado o fallado varias altas seguidas** y se avisa una vez, a quien configura el boletín, con "Mailchimp rechaza las altas del boletín". El boletín sigue visible. Un alta que sale bien reinicia la cuenta.

Casi siempre es que la audiencia tiene campos obligatorios que el formulario no pide. Para arreglarlo:

1. En Mailchimp, abre la audiencia y revisa sus campos. Quita la obligatoriedad de los que no sean el correo.
2. Haz un alta de prueba desde la web con una dirección tuya que no esté ya en la lista: una ya suscrita o pendiente no cuenta como alta y no reinicia el aviso.
3. Cuando una sale bien, el aviso desaparece.

## Quien pide que se borren sus datos

Cuando se borran los datos de una persona, la web la borra también de la lista de Mailchimp, para siempre. No tienes que hacer nada. Si se da de baja solo del boletín, Mailchimp conserva su dirección marcada como baja.

- **Solo mira la lista guardada aquí.** Ni la copia ni el borrado de los datos de una persona llegan a las demás audiencias de tu cuenta de Mailchimp. Si está en alguna, bórrala allí a mano.
- **Si Mailchimp no responde**, la web lo intenta cada hora hasta conseguirlo. Mientras tanto, los ajustes del boletín dicen cuántas personas quedan y por qué, y te llega un aviso.
- **Volver a suscribirse.** Mailchimp solo deja volver a una dirección borrada desde su propio formulario. Por eso la web ofrece un enlace a ese formulario a quien no recibe el correo de confirmación. Si alguien lo usa mientras su borrado sigue pendiente, se le borra igualmente y tendrá que apuntarse otra vez.

### Si cambias de lista

La lista anterior deja de mirarse en cuanto guardas la nueva. Antes de cambiarla:

1. En los ajustes del boletín, comprueba que no quede nadie por borrar.
2. Guarda la lista nueva.
3. En Mailchimp, abre la audiencia anterior y borra para siempre a sus contactos, o borra la audiencia entera si ya no la usas. Archivarlos no basta: Mailchimp conserva sus datos.

### Si queda alguien por borrar

Con **Reintentar ahora** la web lo intenta sin esperar a la hora siguiente. Si el motivo es la clave o la lista, arréglalas primero: la clave tiene que ser de la misma cuenta de Mailchimp.

> [!WARNING]
> **Dar por borradas** aparece cuando el fallo no se arregla solo: al momento si es la clave o la lista, y al cabo de un día si Mailchimp no responde. Hace que la web deje de intentarlo, y no se puede deshacer. Úsalo solo si has comprobado que esas personas ya no están en Mailchimp, por ejemplo porque la cuenta ya no existe.

Mientras la clave o la lista no funcionen, nadie podrá descargar una copia de sus datos. Si ya no usas Mailchimp, deshabilita el módulo cuando no quede nadie por borrar.

### Si la web ya no sabe a quién borrar

Pasa cuando cambia la clave de la aplicación. Los ajustes dicen cuántas personas son, qué días se borraron sus datos de la web y en qué audiencia estaban. Quiénes son ya no pueden decirlo, porque estaba cifrado con la clave anterior.

1. Pregunta a quien lleva el servidor si conserva la clave anterior. Si la añade como clave antigua, la web lo intenta otra vez cada hora. Si sigue sin conseguirlo, los ajustes del boletín dicen por qué.
2. Si no la conserva, hay que buscarlas. Estas pistas ayudan, aunque ninguna es segura por sí sola:
   - **Las peticiones de borrado que haya recibido la asociación.** Mira también las de un mes antes, porque desde que alguien se da de baja hasta que se borran sus datos pueden pasar hasta 30 días.
   - **La página Personas → Datos personales**, que solo ve la administración. Dice qué días se borraron allí datos de alguien y quién lo hizo, por si lo recuerda.
   - **Los contactos de esa audiencia que no tienen cuenta en la web.** Entre ellos puede haber cuentas borradas por falta de uso, que nadie pidió borrar. Pero también hay quien se suscribió sin tener cuenta, así que no borres a nadie solo por eso.
3. Cuando sepas quién es una de ellas, bórrala en Mailchimp para siempre. Archivarla no basta.
4. Cuando las hayas borrado a todas, pulsa **Ya las he borrado a mano**. Las demás que queden por borrar siguen pendientes.

> [!WARNING]
> Si no consigues saber quiénes son, no pulses el botón. Seguirán pendientes y la web podrá borrarlas si aparece la clave anterior. Mientras tanto te llegará un aviso cada semana. Tampoco borres la audiencia entera, porque perderías a todos los suscriptores. Eso solo sirve si ya no usas Mailchimp.

### Si vas a deshabilitar o desinstalar el boletín

Antes, mira en los ajustes del boletín si queda alguien por borrar y qué falta para conseguirlo. Si queda alguien, la web te lo dice al hacerlo, con cuántas personas son:

- **Al deshabilitarlo**, siguen anotadas, pero no se borran ni te llega ningún aviso hasta que lo habilites de nuevo.
- **Al desinstalarlo conservando sus datos**, pasa lo mismo hasta que lo instales y lo habilites otra vez.
- **Al desinstalarlo borrando sus datos**, esas anotaciones se pierden y la web ya no vuelve a intentarlo.

Si ya no usas Mailchimp, borra allí todas las audiencias que hayas usado con la web, no solo la última: puede quedar alguien por borrar en una anterior.

## Si algo no sale bien

- **No me deja guardar la clave**: no parece de Mailchimp. Debe acabar en un guion y el servidor, por ejemplo `-us21`.
- **El desplegable de listas está vacío**: pulsa **Probar conexión**. Si falla, revisa la clave.
- **Cambió la clave de la aplicación y la clave de Mailchimp ya no se lee**: vuelve a escribirla y guarda.
- **No pasa nada al probar mientras impersonas a otra cuenta**: durante una impersonación la web no llama a Mailchimp.

[[action:filament.admin.configuracion.pages.boletin|Abrir los ajustes del boletín]]
