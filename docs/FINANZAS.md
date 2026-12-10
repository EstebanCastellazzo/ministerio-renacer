# Panel de Finanzas (solo administradores)

Panel privado para llevar los servicios que paga la iglesia: nombre, número de
referencia, último pago, vencimiento y una tilde para marcar cada uno como pagado.

- **Dirección:** `https://tudominio.com/admin/`
- **Quién entra:** solo usuarios con rol `admin`, con email y contraseña.

## Puesta en marcha (una sola vez)

1. **Subí los archivos** al hosting: carpeta `admin/`, `css/admin.css`, `js/admin.js` y `js/admin-ingresos.js`.
2. **`config.php`**: el panel usa el mismo `config.php` que las inscripciones
   (ver [BASE-DE-DATOS.md](BASE-DE-DATOS.md)). Si ya lo tenés, no hay que tocar nada.
3. **Tablas**: en phpMyAdmin, elegí la base del sitio → pestaña **SQL** → pegá el
   contenido de [`sql/finanzas.sql`](../sql/finanzas.sql) → **Continuar**.
4. **Usuario administrador**: en la misma pestaña **SQL**, ejecutá:

   ```sql
   INSERT INTO usuarios (email, password_hash, nombre, rol)
   VALUES ('tu@email.com', 'HASH_DE_LA_CONTRASEÑA', 'Tu nombre', 'admin');
   ```

   La contraseña **nunca** se guarda en texto: se guarda su *hash*. Para
   generarlo, corré esto en cualquier PHP (o pedilo por el chat de trabajo):

   ```bash
   php -r 'echo password_hash("TU_CONTRASEÑA", PASSWORD_DEFAULT), PHP_EOL;'
   ```

   > Este repositorio es público: no subas a GitHub ni el email, ni la
   > contraseña, ni el hash.

## Usarlo como app en el celular

- **iPhone**: abrí `/admin/` en Safari → botón Compartir → **Agregar a inicio**.
- **Android**: abrí `/admin/` en Chrome → menú ⋮ → **Agregar a la pantalla principal**.

Queda un ícono "Finanzas" que abre el panel a pantalla completa.

## Cómo funciona

- **Agregar servicio**: nombre, empresa (opcional), número de referencia
  (opcional) y la fecha de vencimiento del mes. Los meses siguientes se cargan
  solos con el mismo día; si un mes vence otro día, editá el servicio y cambiá la fecha.
- **Tilde de pagado**: al marcarla se guarda la fecha de hoy como último pago y
  el servicio pasa a "Ya pagado". Si te equivocaste, destildalo.
- **Recordatorios**: aparecen arriba del calendario cada vez que abrís el panel:
  cuando pasó un mes desde que pagaste las facturas del mes anterior, cuando a
  un servicio le faltan 7 días o menos, y cuando hay algo vencido.
- **Eliminar un servicio** lo saca de los meses sin pagar; los pagos ya hechos
  quedan guardados en la base.

## Cargar con foto de la factura (opcional)

Con una API key de Claude, el panel suma el botón **Cargar con foto de la
factura**: sacás la foto (o subís el PDF) y el formulario aparece completo con
servicio, empresa, número de referencia, vencimiento y monto para que lo revises y guardes.

1. Entrá a `platform.claude.com` → **API keys** → **Create key** (nombre sugerido: `Renacer`).
   En **Billing** tiene que haber crédito cargado.
2. En el hosting, abrí `config.php` y agregá la línea (ver `config.ejemplo.php`):

   ```php
   'anthropic_key' => 'sk-ant-...',
   ```

3. Recargá el panel: aparece el botón al lado de "Agregar servicio".

A tener en cuenta:

- La key va **solo** en `config.php` del hosting. Nunca en GitHub ni en un chat.
- La foto se envía a Anthropic para leerla y no se guarda en el servidor.
- Nada se guarda solo: siempre revisás el formulario antes de tocar "Guardar".
- Si el servicio ya estaba cargado (mismo nombre o misma referencia), se actualiza
  su vencimiento en vez de duplicarlo.
- Hay un tope de 40 lecturas por día. Cada lectura cuesta unos centavos de dólar.

## Diezmos y ofrendas

La pestaña **Diezmos y ofrendas** junta dos frentes y arma sola el resumen del mes
(total, diezmos, ofrendas y misiones, gráfico de 12 meses, crecimiento y tabla mes por mes).

**Lo físico, por reunión.** Cada domingo (o cualquier día) es una línea con su total.
Al abrirla se ve el detalle: diezmos con cada persona, la ofrenda como total y la
ofrenda de misiones con cada persona.

- **Cargar cuaderno o planilla con fotos** (hasta 4 fotos juntas):
  - la **página del libro**, con un renglón por reunión (fecha, total y firmas):
    carga el total de todos esos días de una vez;
  - la **planilla de una reunión**, con el detalle por persona: carga ese día.
  Siempre aparece todo para revisar antes de guardar.
- **El cuaderno manda sobre el total**: el día vale lo que dice el libro. Lo que
  todavía no tiene planilla figura como "sin detalle", y el panel avisa cuánto
  falta detallar o si el detalle supera al cuaderno.
- Los domingos pasados sin cargar aparecen como "Falta cargar".

**Lo digital, por mes.** Mercado Pago es una sola línea por mes; al abrirla está cada
transferencia con persona y fecha.

- **Subir resumen de Mercado Pago**: el PDF del resumen de cuenta (hasta 4 MB) o
  fotos. Solo se toma la plata que entró; pagos, comisiones y retiros se ignoran.
- Se puede subir el resumen del mismo mes varias veces: lo que ya estaba cargado
  se saltea.
- Lo que no dice si es diezmo, ofrenda o misiones queda en **Sin clasificar**: se
  toca y se elige.

A tener en cuenta:

- Todo se puede cargar o corregir a mano, y borrar un día o un mes de Mercado Pago
  para volver a cargarlo.
- Los nombres de las personas se guardan en la base del sitio y solo los ven los
  administradores. Las fotos y el PDF se envían a Anthropic para leerlos y no se
  guardan en el servidor.
- Las tablas `ingresos` e `ingresos_dias` se crean solas.

## Monto de cada servicio y gasto del mes

Cada servicio puede llevar el **monto del mes** (se carga a mano, con la foto de la
factura o por email). Con al menos un monto cargado aparece **Gasto del mes**: el
total, un gráfico con cómo está compuesto, cuánto ya se pagó y la comparación con el
mes anterior.

## Facturas por email (opcional)

Las empresas no ofrecen una conexión directa, pero casi todas mandan la factura
por email. El panel puede leer una casilla y cargar solo el monto y el vencimiento.

1. **Creá una casilla** en cPanel → *Email Accounts*, por ejemplo
   `facturas@tudominio.com`.
2. **Poné esa dirección** como email de facturación en cada empresa (o reenviá las
   facturas ahí con una regla de tu correo).
3. **Activá la extensión `imap`** en cPanel → *Select PHP Version* → *Extensions*.
4. En `config.php` agregá (ver `config.ejemplo.php`):

   ```php
   'facturas_correo' => [
       'host'    => 'mail.tudominio.com',
       'usuario' => 'facturas@tudominio.com',
       'clave'   => 'LA_CONTRASEÑA_DE_LA_CASILLA',
   ],
   ```

5. **Programá la revisión** en cPanel → *Cron Jobs*, una vez por hora:

   ```
   php /home/TU_USUARIO/public_html/admin/cron.php
   ```

   Si el hosting no tiene Cron Jobs, igual funciona: en el panel aparece el botón
   **Revisar la casilla de facturas**.

Cómo se comporta:

- Si la factura trae el **mismo número de referencia** que un servicio ya cargado,
  actualiza sola el vencimiento y el monto de ese mes.
- Si no la reconoce, queda en **Llegaron por email** para revisarla y agregarla, o
  descartarla. Nunca crea un servicio sola ni marca nada como pagado: a una casilla
  le puede llegar cualquier cosa, incluso facturas falsas.
- Publicidad y avisos sin factura se ignoran.
- Para que las facturas se asocien solas, cada servicio tiene que tener cargado su
  número de referencia.

## La factura guardada y su código QR

Cada vez que se carga una factura (con foto, con PDF o porque llegó por email), el panel
guarda el archivo original. Al tocar el lápiz de un servicio aparece abajo del formulario:

- **Ver la factura**: abre la foto o el PDF tal cual llegó.
- **El código QR**, si la factura trae uno, dibujado de nuevo bien nítido y con un botón para
  copiar lo que dice. El panel avisa de qué clase es:
  - *QR para pagar*: se escanea con Mercado Pago o la app del banco **desde otro celular**
    (un teléfono no puede escanear su propia pantalla).
  - *QR fiscal (ARCA)*: es el que traen casi todas las facturas; sirve para comprobar que
    la factura es real, **no para pagar**.
  - *QR de la factura*: lleva a una página de la empresa.

Se guarda una factura por servicio y por mes (la nueva reemplaza a la anterior). Los archivos
quedan en la base de datos, no en una carpeta, así que solo se ven con la sesión iniciada.
El QR se busca en el celular o la compu de quien abre el servicio, con las librerías de
`js/vendor/` (ver `js/vendor/LEEME.md`); no se manda a ningún otro lado.

## Seguridad

- Contraseñas guardadas con `password_hash()`; sesión con cookie `HttpOnly`.
- Después de 8 intentos fallidos desde la misma IP hay que esperar 15 minutos.
- Con la casilla **Mantener la sesión iniciada en este dispositivo** marcada, ese
  celular o computadora no vuelve a pedir contraseña mientras se use al menos una
  vez cada 90 días. Tocar **Salir** hace que ese dispositivo deje de estar recordado.
- Sin la casilla, la sesión se cierra al cerrar la app o a las 12 horas sin uso.
- No marques la casilla en un dispositivo compartido.
- Usá el panel siempre por `https://`.
