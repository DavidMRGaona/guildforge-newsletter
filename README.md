# Boletín

Suscripción al boletín de la asociación desde la web, con una lista de Mailchimp.

## Qué hace

La web no guarda suscriptores: cada alta va a una lista (audiencia) de Mailchimp con doble confirmación, y las campañas se siguen preparando y enviando desde Mailchimp. El módulo añade:

- el **bloque «Suscripción al boletín»**, para el pie de página y para las ventanas emergentes;
- la **página `/newsletter`**;
- la **sección «Boletín» de Ajustes de la cuenta**, para ver el estado, suscribirse y darse de baja (solo con el email verificado);
- la **casilla «Quiero recibir el boletín»** del registro;
- los **ajustes** en *Sistema → Configuración → Boletín*;
- la **copia y el borrado de los datos personales** de cada suscripción, también en Mailchimp;
- la **vigilancia de la conexión**: si Mailchimp deja de funcionar, el boletín se oculta, se avisa a quien lo configura y vuelve solo cuando Mailchimp responde;
- dos **guías de ayuda**, una para el panel y otra para la web.

## Requisitos

- GuildForge core `^3.132.0`
- PHP >= 8.5, Laravel >= 13, Filament 5
- Una cuenta de Mailchimp con una audiencia y una clave de API
- El planificador (`schedule:run` cada minuto) y un worker de colas en marcha: las altas, las bajas y los avisos van en cola, y la comprobación de la conexión la lanza el planificador

El core rechaza el módulo si no se cumplen los requisitos de versión (`module.json` → `requires`).

## Instalación

1. Descarga `newsletter-X.Y.Z.zip` de la última release de `DavidMRGaona/guildforge-newsletter` en GitHub.
2. En el panel, activa el modo mantenimiento (**Sistema → Configuración → Configuración del sitio** → pestaña **Mantenimiento**).
3. En **Módulos**, pulsa **Instalar / actualizar** y sube el ZIP.
4. Pulsa **Habilitar** en el módulo: la primera vez ejecuta sus migraciones.
5. Desactiva el modo mantenimiento.

Las versiones nuevas se aplican desde **Actualizaciones de módulos** (también con el modo mantenimiento activo) o con `php artisan module:update newsletter`.

### En desarrollo

Con el repositorio clonado en `src/modules/newsletter`, desde `src/`:

```bash
php artisan module:discover
php artisan module:enable newsletter
```

Los componentes Vue se compilan con las herramientas del core:

```bash
docker exec guildforge_node npm run build:module -- newsletter
```

En las releases los assets los compila el CI y van dentro del ZIP.

## Configuración

Resumen; el detalle de cada campo está en [Ajustes](#ajustes) y en la guía de ayuda del panel.

1. En Mailchimp, crea una clave de API (*Profile → Extras → API keys*) y revisa que la audiencia no tenga campos obligatorios aparte del correo.
2. En el panel, abre **Sistema → Configuración → Boletín**, pega la clave, pulsa **Probar conexión**, elige la lista y revisa el texto del consentimiento y el enlace a la política de privacidad.
3. Pulsa **Guardar**: si la conexión funciona, el boletín ya se ofrece en la web.

## Permisos

El módulo define un único permiso, `newsletter.configure` («Configurar el boletín», guardado como `newsletter:newsletter.configure`). Da acceso a la página de ajustes, a la guía del panel y a los avisos de que Mailchimp ha dejado de funcionar. Ningún rol lo tiene por defecto y no está reservado a la administración: se marca a mano en el editor de roles (pestaña *Boletín*). Suscribirse y darse de baja no necesitan permisos.

## Privacidad

- **La web no guarda suscriptores ni sus emails.** El email y el nombre van directos a la lista de Mailchimp, que es quien manda los correos y guarda a la gente.
- En los logs solo aparece una huella del suscriptor firmada con la clave de la aplicación (`SubscriberFingerprint`), la operación, el código HTTP y el título del error de Mailchimp. Nunca el email, el detalle del error, que suele repetirlo, ni el MD5 con el que Mailchimp identifica a la gente: quien tenga una lista de emails puede reconocerlos por él.
- Quien se da de baja del sitio o pide que se borren sus datos se borra también de Mailchimp, para siempre (ver "Datos personales").
- Los trabajos en cola con un email van cifrados, y se borra su copia de `failed_jobs` si se rinden.
- La clave de API se guarda cifrada y no se vuelve a mostrar.
- La sección de Ajustes de la cuenta solo actúa sobre el email de la cuenta y solo con el email verificado.
- Durante una impersonación no se llama a Mailchimp.

## Comandos y planificador

| Comando | Qué hace |
|---|---|
| `newsletter:check-connection` | Comprueba que Mailchimp acepta la clave y la lista guardadas. El planificador lo lanza cada día a las 06:30 (zona de visualización). Sale con error si la comprobación falla o no puede ejecutarse |
| `newsletter:check-connection --recheck` | Solo comprueba si la última comprobación falló o hay una respuesta sin confirmar. El planificador lo lanza cada 30 minutos, y es lo que devuelve el boletín en cuanto Mailchimp vuelve |
| `newsletter:finish-erasures` | Borra de Mailchimp a quien falta por borrar, avisa si toca y olvida lo ya hecho. El planificador lo lanza cada hora, en el minuto 20. Sale con error mientras quede alguien |
| `knowledge:lint --module=newsletter` | Valida las guías de ayuda del módulo (el core las sincroniza al habilitar o actualizar el módulo) |

## Guías de ayuda

- `newsletter.panel.settings` («Conectar el boletín con Mailchimp»): para quien tenga `newsletter.configure`. La página de ajustes tiene un botón de ayuda que la abre.
- `newsletter.site.subscribe` («Suscribirte al boletín y darte de baja»): para la gente con sesión iniciada, mientras el boletín esté disponible (capacidad `newsletter.available`).

## Tareas al poner el módulo en un sitio

1. Instalar y habilitar el módulo, y comprobar que el planificador y el worker de colas están en marcha.
2. En Mailchimp: crear la clave de API y revisar los campos obligatorios de la audiencia.
3. En el panel: configurar el boletín (clave, lista, consentimiento y política de privacidad) y guardar con la conexión correcta.
4. Dar el permiso «Configurar el boletín» a quien deba gestionarlo y avisar de que recibirá los avisos si Mailchimp falla.
5. Añadir el bloque «Suscripción al boletín» al pie (*Sitio web → Pie de página*) y, si se quiere, a una ventana emergente.
6. Crear (o cambiar) un enlace del menú público a `/newsletter`.
7. Hacer un alta de prueba con una dirección propia y confirmar el correo de Mailchimp.

## Ajustes

Desde aquí, el resto describe cómo funciona el módulo por dentro.

En **Sistema → Configuración → Boletín** (necesita `newsletter.configure`; el botón «Configuración» de *Módulos* lleva aquí):

- **Proveedor**: solo Mailchimp.
- **Clave de API**: se crea en Mailchimp (*Profile → Extras → API keys*). Se guarda cifrada con la clave de la aplicación y no se vuelve a mostrar; dejar el campo vacío al guardar conserva la guardada. Si `APP_KEY` cambia sin dejar la anterior en `APP_PREVIOUS_KEYS`, la clave deja de poder leerse y hay que volver a escribirla.
- **Servidor**: sale de la clave (lo que va tras el último guion, por ejemplo `us21`). Solo se aceptan claves con esa forma, porque el servidor es el nombre del host al que se envía la clave.
- **Lista**: desplegable con las listas de la cuenta, que se cargan con **Probar conexión**. Probar no guarda nada.
- **Texto del consentimiento** y **enlace a la política de privacidad** (una dirección `https://…` o una ruta de la web, como `/privacidad`).

Guardar comprueba siempre la conexión y guarda la fecha y el resultado de la última comprobación, que se ven arriba de la página. Los ajustes se guardan aunque la conexión falle, pero entonces el boletín no se ofrece en la web.

## Salud del proveedor

- `newsletter:check-connection` se lanza cada día en el planificador (06:30, en la zona de visualización) y también a mano. Pregunta a Mailchimp con la clave y la lista guardadas y guarda el resultado. Sale con error si la comprobación falla o no ha podido ejecutarse.
- **Caída**: una comprobación que falla deja el módulo no disponible (se ocultan el bloque, la página, la sección «Boletín» de Ajustes de la cuenta y la casilla del registro) y avisa, una sola vez por caída, a quien tenga `newsletter.configure`: la notificación `newsletter.provider-down` va por la campana y por correo, según las preferencias de cada persona. Una comprobación correcta (la diaria, la de un fallo repetido, la de reintento o la de guardar los ajustes) lo restablece y permite avisar de la siguiente caída. Si la caída ya se vio al guardar los ajustes, no se vuelve a avisar.
- **Mailchimp sin respuesta** (tiempo agotado, 429, 5xx): no apaga el boletín a la primera. Cuenta como caída solo con dos respuestas así seguidas, separadas al menos 10 minutos. Cualquier otro fallo (clave rechazada, lista inexistente…) lo apaga a la primera.
- **Reintento**: `newsletter:check-connection --recheck` cada 30 minutos en el planificador. Solo comprueba si la última comprobación falló o hay una respuesta sin confirmar, así que restablece el boletín en cuanto Mailchimp vuelve.
- **Altas fallidas**: tres seguidas (`SubscribeFailureCounterInterface`) piden una comprobación en cola, como mucho una cada 15 minutos. El disparador solo lanza la comprobación: nunca apaga el boletín, porque cualquiera puede provocar fallos con direcciones malas.
- **Altas rechazadas con la conexión sana**: si la racha llega a 5 mientras la comprobación pasa (por ejemplo, un campo obligatorio de la audiencia que el formulario no pide), se avisa una vez por racha a quien configura el módulo, con la misma categoría, y los ajustes muestran la racha. No apaga el boletín. Un alta que sale bien reinicia la racha.
- **Sin carreras**: `NewsletterSettingsRepositoryInterface::recordCheck()` es un compare-and-set. Bajo un cierre de caché (que también toma `save()`) lee la fila directamente de la tabla, no de la caché de ajustes, y escribe solo `last_check` si la clave, la lista y la última comprobación guardada siguen siendo las del inicio. Devuelve la comprobación que sustituyó, y el aviso de caída depende de ella: así una comprobación lenta nunca pisa un «ok» más nuevo ni avisa dos veces.
- Durante una impersonación no se comprueba, no se registra nada y no se avisa. Los ajustes del panel muestran el estado y la fecha de la última comprobación, y si el boletín está oculto por una caída.

## Disponibilidad

`NewsletterAvailabilityInterface::isAvailable()` decide si el boletín se puede ofrecer: el módulo está habilitado, hay clave y lista guardadas y la última comprobación fue correcta. No llama a Mailchimp y falla cerrado: cualquier cosa que no se pueda leer cuenta como no disponible. Todas las superficies del módulo preguntan aquí antes de mostrarse.

## Proveedor

`NewsletterProviderInterface` (`subscribe`, `status`, `unsubscribe`, `checkConnection`) usa los ajustes guardados, que lee en cada llamada. `MailchimpProvider` (con `MailchimpClient`, que manda todas las peticiones) habla con la API de Marketing v3 con el cliente HTTP de Laravel (sin SDK), con tiempos de espera cortos (3 s para conectar, 5 s en total). Los miembros se identifican con el MD5 del email en minúsculas. Al pedir el alta, según el estado previo en Mailchimp:

| Estado previo | Qué hace |
|---|---|
| No está en la lista | `PUT` con `status_if_new: pending`: Mailchimp manda la confirmación |
| `unsubscribed`, `archived` o `transactional` | Vuelve a `pending`, que reenvía la confirmación |
| `subscribed` o `pending` | Nada |
| `cleaned` (rebotado) | Nada: la API no permite reactivarlo; se registra solo la huella |

Si Mailchimp rechaza el email (`400`) porque se borró para siempre, el resultado es `DeletedForGood`. Con cualquier otro `400` es `Rejected` y se registra la huella con el título del error. Los demás errores llegan como `NewsletterProviderException` con un `ConnectionFailure` (`unreachable`, `invalid_api_key`, `list_not_found`, `request_failed`, `not_configured`, `unreadable_record`, `impersonation`). `checkConnection()` nunca lanza: devuelve el fallo en el resultado, y cualquier error inesperado cuenta como `request_failed` (en el log va solo su clase).

`status()` devuelve `subscribed`, `pending`, `unsubscribed` (también `archived`, que se puede reactivar), `not_found` (también `transactional`) o `blocked` para un email rebotado (`cleaned`), al que no se le debe ofrecer suscribirse porque la API no lo deja volver.

Los ajustes se leen y se descifran una vez por petición o trabajo en cola (repositorio y disponibilidad con binding `scoped`); guardar descarta la copia.

## Datos personales

Los suscriptores están en Mailchimp, y mandarlos allí cuenta como guardarlos: el módulo ofrece dos fuentes del contrato de datos personales del core:

- `newsletter.subscription` (`SubscriptionPersonalDataSource`), la suscripción. Es de una dirección, no de una cuenta. Por eso vale para emails sin cuenta y, en una cuenta, solo cuenta su email verificado. Es la que describen los apartados siguientes.
- `newsletter.registration-choice` (`RegistrationChoicePersonalDataSource`), que la cuenta marcó la casilla del registro, y cuándo. Es de la cuenta y está en la web, solo mientras no verifica su email. No pregunta a Mailchimp.

**Solo la lista de los ajustes.** Ni las demás audiencias de la cuenta de Mailchimp ni la lista que hubiera antes se miran. Al elegir otra lista, los ajustes lo avisan.

### La copia

`SubscriberDataInterface::record()` lee lo que Mailchimp guarda de la persona en esa lista: estado, campos de la lista con su nombre, etiquetas, grupos, permisos, notas de la asociación, IP y fechas del alta, ubicación aproximada, formato e idioma, suscripción por SMS, aperturas, clics y el resto de la actividad (5000 anotaciones como mucho, y si hay más se dice). Quedan fuera los identificadores internos de Mailchimp, quién de la asociación escribió una nota y lo que se le contestó.

Son varias peticiones seguidas, con 5 segundos cada una y 30 en total. Si Mailchimp no responde, la copia falla entera: nunca dice que no hay suscripción sin saberlo.

### El borrado

`eraseFor()` corre dentro de una transacción, y también para una vista previa que se deshace, así que no llama a Mailchimp. Lo hace en dos pasos:

1. En la transacción, `PendingErasures::register()` anota el borrado en `newsletter_pending_erasures`.
2. Tras el commit, `FinishPendingErasureJob` lo pide a Mailchimp. Lo que no se consigue lo repite `newsletter:finish-erasures` cada hora, sin rendirse nunca.

Un Mailchimp caído no frena la baja de nadie, y el borrado nunca se da por hecho. `erase()` solo termina bien con un 204 exacto de `delete-permanent`, o con un 404 del suscriptor después de comprobar que la lista existe, porque Mailchimp responde el mismo 404 cuando falta la lista. Cualquier otro 2xx y las redirecciones, que no se siguen, son fallos.

La tabla no guarda el email, el nombre ni la cuenta: solo el MD5 que pide Mailchimp, cifrado, y una huella firmada para no repetir. El MD5 se vacía al terminar y la fila se borra a los 30 días (`PendingErasures::DAYS_KEPT_ONCE_DONE`), lo mismo que dura la marca de la casilla del registro. Con menos, una marca antigua podría volver a apuntar una dirección ya borrada.

| Situación | Copia | Borrado |
|---|---|---|
| El boletín nunca se ha configurado | Nada | Hecho, no hay a quién borrar |
| Los ajustes o la clave guardada no se pueden leer | Falla | Falla, no se borra nada |
| Clave caducada, lista inexistente o Mailchimp sin respuesta | Falla | Queda pendiente |
| Cuenta con el email sin verificar | Solo que marcó la casilla del registro, si la marcó | Se borra esa marca. No toca Mailchimp |

**Una clave caducada hace fallar la copia de todos** hasta arreglarla o desactivar el módulo. Es la regla general del contrato: nunca una copia incompleta.

### Altas y borrados de la misma persona

El orden se decide en milisegundos con lo que guarda la fila: cuándo se pidió el borrado (`asked_ms`) y cuándo se pidió después un alta en la web (`signup_asked_ms`, solo si esa persona tiene un borrado). Un alta y un borrado de la misma dirección nunca van a la vez, ni dos borrados (`SubscriberLock`).

| Qué pasa | Qué se hace |
|---|---|
| Un alta que estaba en cola cuando se pidió el borrado | Se descarta |
| Un alta que lleva en cola más de 7 días | Se descarta: es demasiado vieja para actuar sobre ella |
| Una dirección borrada después de marcar la casilla del registro y antes de verificarla | La marca se borra sin pedir el alta |
| Un alta pedida en la web con el borrado pendiente en la misma lista | Primero termina el borrado |
| Alguien se apunta con el formulario de Mailchimp mientras su borrado está atascado | Se borra igualmente y tendrá que apuntarse otra vez. Nada demuestra que fuera esa persona: la audiencia puede no pedir confirmación, y una importación da los mismos datos |
| Se pide otra vez un borrado pendiente | No cambia nada, salvo que conste un alta posterior en la web: entonces cuenta como pedido ahora |
| Se pide otra vez un borrado ya hecho | Si consta un alta posterior en la web, se reabre. Si no, no se escribe nada y `CheckErasedSubscriberJob` pregunta a Mailchimp tras el commit: se reabre si la persona está en la lista, o si Mailchimp no responde en ningún intento. Si la limpieza ya se llevó la fila, se crea otra con la hora de la petición |

Se acepta que, si `CheckErasedSubscriberJob` se pierde (por ejemplo, al vaciar la cola a mano), nadie pregunte: nada en la web sabe que esa persona volvió.

**Avisos y panel.** A quien configura el boletín se le avisa (categoría obligatoria `newsletter.erasures-waiting`) al momento si la clave o la lista no valen, a las 24 horas si Mailchimp no responde y, después, cada semana mientras quede alguien. Los ajustes dicen cuántas personas quedan y por qué, con **Reintentar ahora** y **Dar por borradas**. Este último aparece solo cuando ya toca avisar, deja fuera los fallos que la clave anterior de la aplicación ya ha resuelto (se repiten solos en la pasada siguiente), dice a cuántas alcanza, actúa solo sobre las que había al abrir el diálogo y pide confirmarlo con una casilla. En el registro quedan sus ids, el motivo de cada una y quién lo hizo.

**Al deshabilitar o desinstalar.** `warningsBeforeRemoval()` (core#1379, core ≥ 3.132) dice cuántos pendientes hay y qué pasa con ellos, sin impedir nada: con el módulo deshabilitado esperan, si se desinstala conservando los datos esperan hasta instalarlo y habilitarlo otra vez, y si se desinstala borrándolos se pierden. En ese último caso el core exige una casilla. El core pregunta sin registrar ni arrancar el proveedor, así que solo se usan la tabla y las traducciones. Si no se pueden contar, falla, y el core dice que no se ha podido comprobar.

**Si cambia `APP_KEY`.** El MD5 cifrado y la huella dependen de esa clave.

- **Con la anterior en `APP_PREVIOUS_KEYS`** no se pierde nada: el MD5 se descifra con ella y las filas se buscan por la huella de cada clave (`SubscriberFingerprint::everyOneOf()`). El candado va siempre con la clave actual. Conviene dejarla ahí al menos 30 días y mientras quede algún pendiente.
- **Sin ella**, los pendientes anteriores no se pueden leer (`PendingErasures::unreadable()`). Los ajustes dicen cuántos son, entre qué días y de qué audiencia, para buscarlos a mano en Mailchimp. Se avisa de ellos sin esperar a un intento fallido, pero como pueden quedarse ahí para siempre no tapan a los demás: si hay otro fallo que alguien puede arreglar, el aviso habla de ese y no espera a que pase la semana del suyo. Tienen su propio botón, **Ya las he borrado a mano**, con la misma casilla y el mismo registro. **Dar por borradas** los deja fuera, y al revés: quien borra a mano los ilegibles no dice nada de los demás. Si la clave aparece y se añade, se terminan solos. Las altas que estuvieran en cola van cifradas y fallan sin llamar a Mailchimp.
- **Riesgo aceptado sin la anterior.** Las huellas de los borrados hechos tampoco se reconocen. Si alguien marcó la casilla del registro, se borró después su dirección sin borrar la cuenta y verifica el email tras el cambio de clave, dentro de los 30 días que dura la marca, se pide el alta. Mailchimp la rechaza si la dirección se borró allí para siempre. Si no, le manda el correo de confirmación, así que nadie entra en la lista sin confirmarlo.

**Volver a suscribirse.** Mailchimp no deja volver por la API a una dirección borrada para siempre: solo desde su propio formulario. La web no puede decírselo a nadie sin revelar que se borró, así que ofrece ese formulario a todo el que pide el alta. Su dirección la guarda la comprobación de la conexión (`signup_url`). Ese rechazo no cuenta como un fallo de Mailchimp.

**Límites.** Quien cambió de email puede seguir suscrito con el anterior, que solo se encuentra buscando esa dirección. Lo mismo pasa con quien marcó la casilla del registro antes de la versión que espera a la verificación y nunca verificó su email: en la lista no hay nada que distinga esas altas de las que pidió la dueña de la dirección, así que no se tocan. Mientras dura el plazo para arrepentirse de una baja, el boletín sigue llegando: la baja borra los datos cuando termina ese plazo.

### Política de privacidad

Lo que la política de privacidad del sitio dice del boletín está en `src/Infrastructure/Legal/NewsletterPolicyPieces.php` (contrato del core `docs/modules/privacy-policy-pieces.md`), solo en castellano y sin `lang/`. **Si cambia qué datos se guardan, cuánto tiempo o quién los ve, hay que repasar ese texto en el mismo cambio.** `tests/Feature/Legal/PrivacyPolicyPiecesTest.php` compara sus frases con lo que hace el código.

## Formulario de suscripción

El mismo formulario aparece en tres sitios, y en ninguno mientras el boletín no esté disponible:

- **Bloque `newsletter.subscribe`** para el pie (*Sitio web → Pie de página*) y para las ventanas emergentes de anuncios. Sus ajustes son planos: texto de presentación, texto del botón y si se pide el nombre. Con el proveedor caído el bloque no se pinta.
- **Página `/newsletter`** (`newsletter.show`), que responde 404 si el boletín no está disponible (`EnsureNewsletterIsAvailable`, en las dos rutas, antes del límite y de la validación). Las ventanas emergentes nunca salen en ella. El enlace del menú se pone a mano (*Menú público*, enlace a `/newsletter`).

Pide email, nombre opcional y una casilla de consentimiento obligatoria con el texto y el enlace de los ajustes. Lleva un campo trampa (`website`) que la gente no ve: con cualquier valor en él (texto, una lista…) la petición no se valida, recibe la misma respuesta y no se envía nada. Con sesión, el email de la cuenta y el nombre público ya vienen puestos. En el pie configurable toma los colores oscuros del pie y sale compacto: casilla oscura, consentimiento en letra pequeña con el enlace a la política dentro de la misma frase, correo con la etiqueta solo para lectores de pantalla (el texto «Correo electrónico» hace de marcador) y el botón al lado del campo desde `sm`, en tamaño `sm`; en una ventana, la página `/newsletter` y Ajustes de la cuenta, los de la página y el formulario completo (lo decide la ubicación que el core le da con `useSiteBlockPlacement()`, desde el core 3.78; el formulario recibe `compact` del bloque y no lee la ubicación). Cada error va bajo su campo y lo nombra (`aria-describedby`), el foco va al primero, y el resultado se anuncia y recibe el foco.

`POST /newsletter` (`newsletter.store`) acepta JSON (el formulario lo envía así, sin recargar la página) y formularios normales (vuelve atrás con el mensaje). Tiene un límite por IP (5 por minuto y 20 por hora, que no cuenta mientras el boletín no está disponible) y `email.verified-if-required`: una cuenta que debe verificar su email lo hace antes. La verificación del core va en el grupo `web`, antes que las rutas, así que una cuenta sin verificar recibe su 403 incluso con el boletín no disponible. La respuesta es siempre «Revisa tu correo…», sin decir si el email ya estaba en la lista.

### Qué nombre recibe el proveedor

El nombre de la cuenta (`users.name`) es solo para el equipo y nunca sale hacia el proveedor:

| Alta | Nombre que se envía |
|------|---------------------|
| Desde Ajustes de la cuenta | El nombre público. Sin él, ninguno |
| Con la casilla del registro | El nombre público que tenga la cuenta al verificar el correo. Sin él, ninguno |
| Con el formulario | Lo que la persona escriba. Con sesión viene puesto su nombre público, y vacío si no tiene |

Lo decide `AccountSubscriberName`. Sin nombre no se manda ningún texto en su lugar, porque acabaría en el saludo de los boletines. La web solo escribe en el proveedor al dar de alta (o de nuevo de alta) una dirección: si la persona cambia después su nombre público, el proveedor conserva el que tenía. Tampoco se corrige lo que ya guarda, ni se toca a quien ya está suscrito o pendiente.

Quien vuelve a apuntarse tras una baja deja en el proveedor el nombre de ahora, y si no hay ninguno se vacía el que hubiera (`FNAME`), porque podía ser el de la cuenta. Esa petición lleva `skip_merge_validation`, para que una lista con el nombre obligatorio la acepte. Si aun así el proveedor la rechaza, el alta se repite sin tocar el nombre y queda un aviso en el registro con la huella del suscriptor.

### Alta en cola

El alta se pide a Mailchimp en un trabajo en cola, `SubscribeToNewsletterJob`:

- Implementa `ShouldBeEncrypted` y solo lleva el email, el nombre y cuándo se pidió: el proveedor, con su clave, se resuelve en `handle()`, así que la clave nunca se serializa.
- Hasta 4 intentos, con esperas de 30 s, 2 min y 10 min. Con una clave rechazada, una lista que ya no existe o unos ajustes vacíos se rinde al momento, porque reintentar no lo arregla.
- Se rinde dentro de `handle()`: registra solo la huella del suscriptor y el tipo de fallo, suma un fallo y termina sin lanzar, así que el worker nunca lo da por fallido ni escribe nada en `failed_jobs`.
- `failed()` queda como red para lo que `handle()` no puede capturar (un tiempo agotado, un worker que muere a mitad): hace lo mismo y borra la copia de `failed_jobs`, que el worker escribe después de llamarlo, con un listener de `JobFailed` que corre detrás del suyo.
- Durante una impersonación no se encola nada (`SubscriptionRequesterInterface` comprueba `ImpersonationContextInterface::isActive()`), aunque la respuesta sea la misma.

`SubscribeFailureCounterInterface` cuenta las altas fallidas seguidas, en la caché compartida por los workers: suma uno por cada trabajo que se rinde y por cada email que Mailchimp rechaza (`Rejected`), y solo vuelve a cero cuando Mailchimp escribe en la lista (`ConfirmationRequested`). Las respuestas que no escriben nada (ya suscrito o pendiente, rebotado) lo dejan como está, para que las altas repetidas de quien ya está en la lista no tapen un proveedor que rechaza a todos los nuevos. Es atómico sin bloqueo: `add()` crea la clave con caducidad solo si falta o ha caducado e `increment()` suma sin tocar la caducidad (con el store `database`, un insert y un update con la fila bloqueada); la racha caduca un día después de su primer fallo. La comprobación de salud del proveedor lo lee (ver «Salud del proveedor»): desde el tercer fallo pide una comprobación y, con la racha en 5 y la conexión sana, avisa de que Mailchimp rechaza las altas.

## Ajustes de la cuenta y registro

**Sección «Boletín» de Ajustes de la cuenta** (`/perfil`, pestaña en el hueco `profile-sections`). La página de Ajustes de la cuenta no consulta a Mailchimp: la sección pide el estado a `GET /perfil/boletin` al abrirse. El estado de cada cuenta se recuerda 5 minutos (clave con el hash del id de la cuenta y el hash del email, nunca el email) y los fallos del proveedor no se recuerdan. Según el estado:

| Estado | La sección dice | Botón |
|--------|-----------------|-------|
| `subscribed` | Estás suscrito | Darme de baja |
| `pending` | Te hemos enviado un correo para confirmar | — |
| `unsubscribed` (también no encontrado o archivado) | No estás suscrito | Suscribirme |
| `blocked` (dirección rebotada) | Esa dirección no puede recibir el boletín | — |
| `unavailable` (el proveedor no responde) | No hemos podido consultar | Volver a probar |

**Solo con el email verificado**, sea cual sea el ajuste de verificación del sitio: cualquiera puede registrarse con una dirección que no es suya y no debe poder leer ni cambiar su suscripción. Las tres rutas responden 403 `email_verification_required` a una cuenta sin verificar y la sección solo muestra un aviso con el enlace a `verification.notice`.

`POST` y `DELETE /perfil/boletin` usan siempre el email de la cuenta con la sesión iniciada, nunca uno de la petición, y solo actúan si el estado lo permite (no se encola un alta para una dirección rebotada ni una baja para quien no está en la lista). Ambos van en cola con trabajos cifrados (`SubscribeToNewsletterJob`, `UnsubscribeFromNewsletterJob`). Tras pedir el alta se recuerda «pendiente» solo 60 segundos (el resto de estados, 5 minutos) y se anota por hash que la persona volvió a apuntarse: una baja que esperaba un reintento comprueba la marca y se descarta si el alta fue posterior. Las rutas llevan `auth`, `email.verified-if-required` y `throttle:newsletter-profile` (30 lecturas o 6 cambios por minuto y cuenta) y no existen mientras el boletín no esté disponible. Durante una impersonación la pestaña se oculta (props compartidas) y el servicio y el requester no consultan ni escriben nada. Los trabajos de alta y baja borran de `failed_jobs` su copia cifrada si se rinden (`ForgetsFailedJobCopy`).

**Casilla del registro** (`newsletter.subscribe`, contrato de campos del registro del core): «Quiero recibir el boletín», siempre desmarcada y solo disponible mientras lo esté el boletín. Quien la marca entra en la lista cuando **verifica su email**, exija o no el sitio verificarlo: una dirección que nadie ha demostrado suya quedaría en Mailchimp sin nadie que pudiera borrarla.

1. `SubscribeAfterRegistration` (en cola, `afterCommit`) vuelve a comprobar la disponibilidad y anota la cuenta en `newsletter_registration_choices`: su id y cuándo se registró, nunca el email. Si el email ya está verificado, sigue con el paso 2 en ese instante.
2. `SubscribeOnceVerified` escucha `UserEmailVerified` (core ≥ 3.121.0). `RegistrationSubscriber` recoge la marca y pide el alta con `SubscriptionRequesterInterface`, con el email que tiene la cuenta entonces. La marca se borra y el alta se encola en la misma transacción, así que se pide una sola vez aunque los dos listeners se crucen, y un fallo se reintenta con esperas. Verificar después otra dirección no pide nada.

Los dos toman antes la fila de la cuenta, como hace un borrado: el que llega segundo espera, y con la cuenta anonimizada o desactivada no se anota ni se pide nada.

La marca se borra sin pedir nada si el boletín no está disponible al verificar, si alguien pidió borrar los datos de esa dirección después de marcar la casilla o si pasaron más de 30 días desde el registro (`RegistrationChoices::DAYS_KEPT`). `newsletter:forget-registration-choices` borra a diario las caducadas y las que nadie recogió aunque el email se verificara hace más de 7 días, por ejemplo con el módulo desactivado. A nadie se le apunta más tarde sin que lo espere: puede pedirlo desde su cuenta. También se va con la cuenta, borrada o anonimizada, y sale en la copia de datos (`newsletter.registration-choice`).

## Eventos de uso (analítica)

Con la analítica de uso del core activada (core ≥ 3.105.0), el módulo declara dos eventos con `registerUsageEvents()` y los lanza desde el servidor con `UsagePublisherInterface::record()` (después del commit; nada durante una impersonación, con «no rastrear» o con la analítica apagada). Nunca llevan la dirección de correo, el nombre, el hash del suscriptor ni ningún identificador: solo un valor cerrado.

| Evento | Propiedades | Cuándo |
|--------|-------------|--------|
| `newsletter.subscription.requested` | `placement`: `footer`, `popup`, `link_page`, `page`, `profile`, `registration` u `other` | Se pide un alta. Formulario web: tras `SubscriptionRequesterInterface::request()` en `NewsletterController::store`, nunca con el campo trampa relleno ni desde el trabajo en cola. El navegador manda `placement` (el bloque, con `useSiteBlockPlacement()`; la página `/newsletter`, con `page`); si falta o no es uno de esos cuatro, cuenta como `other`. Perfil: solo si el estado cambia de verdad a «pendiente» (`profile`). Casilla del registro: cuando se pide el alta, al verificar el email (`registration`; el listener va en cola: se registra como el sistema cuando lo ejecuta un worker; con la cola `sync`, como el visitante de esa petición) |
| `newsletter.subscription.cancelled` | ninguna | Baja desde el perfil, solo si había una suscripción que cancelar. **Cuenta solo las bajas hechas desde el perfil**: los enlaces de baja del proveedor nunca llegan a la web |

No hay evento de confirmación: la confirmación ocurre en la página del proveedor y la web no la ve (no hay webhook). `/perfil/*` nunca se mide, así que los eventos del perfil salen con la dirección fija del módulo. Cambiar el nombre de un evento rompe los paneles que se apoyan en él.

## Seguridad

- El email, el nombre y la clave llevan `#[\SensitiveParameter]` en el proveedor, en `SubscriberHash`, en `MailchimpApiKey`, en el trabajo de alta y en quien lo encola, así que no salen en las trazas aunque `zend.exception_ignore_args` esté desactivado.
- Durante una impersonación no se llama a Mailchimp, tampoco desde **Probar conexión** ni al guardar: el proveedor falla con `impersonation`.
- La capacidad `newsletter.available` de las guías pregunta a `NewsletterAvailabilityInterface` en cada llamada, así que la guía de la web desaparece con el boletín.

## Tests

Desde `src/` (o dentro del contenedor `guildforge_app`):

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c modules/newsletter/phpunit.xml
```

`php artisan test` no ejecuta los tests de los módulos.

Los componentes Vue tienen sus tests en `tests/js` (Vitest, Vue Test Utils y happy-dom) y se ejecutan con las herramientas del core, porque importan sus fuentes con `@/`:

```bash
docker exec guildforge_node sh -c 'cd modules/newsletter && ../../node_modules/.bin/vitest run'
```

`tests/js/setup.ts` carga los textos del core y del módulo en castellano y sustituye Inertia (router y enlaces) y el layout del sitio.

## Calidad del código

El módulo pasa las mismas herramientas que el core, con su configuración: Rector, Pint, PHPStan, ESLint, Prettier, `vue-tsc` y Vitest. En cada pull request las ejecuta el job *Quality* de `tests.yml`. Desde la raíz del core:

```bash
make check MODULE=newsletter
```

## Publicar una versión

1. Sube `version` en `module.json` (un módulo nuevo empieza en `0.0.0`, sin publicar).
2. Crea y empuja la etiqueta `vX.Y.Z` (debe coincidir con `version`).
3. El workflow `release.yml` ejecuta los tests contra el core (`main`, o la variable `GUILDFORGE_HOST_REF`), compila los assets y publica `newsletter-X.Y.Z.zip` con su `.sha256` en la release.
