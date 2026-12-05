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
servicio, empresa, número de referencia y vencimiento para que lo revises y guardes.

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

La pestaña **Diezmos y ofrendas** lleva los ingresos de la iglesia y arma sola el
resumen: total del mes, cuánto fue de diezmos, ofrendas y otros, gráfico de los
últimos 12 meses, crecimiento (contra el mes anterior, contra el mismo mes del año
pasado y acumulado del año) y una tabla mes por mes.

- **Cargar con una foto** (necesita la API key de Claude, igual que las facturas):
  sacale una foto a la planilla de conteo, al comprobante de transferencia o a la
  anotación. Aparece la lista de movimientos leídos para revisar, corregir o
  quitar antes de guardar. Nada se guarda solo.
- **Agregar a mano**: fecha, monto, tipo (diezmo, ofrenda u otro), medio
  (efectivo, transferencia u otro) y un detalle opcional.
- **Totales, no personas**: el panel guarda montos por fecha y tipo. Si la planilla
  lista aportes de varias personas, se suman en un solo movimiento y los nombres
  no se guardan.
- **Duplicados**: si lo leído coincide en fecha, tipo y monto con algo ya cargado,
  se marca como "Posible duplicado" para que lo quites si es lo mismo.
- La tabla `ingresos` se crea sola la primera vez que se abre la pestaña.

## Seguridad

- Contraseñas guardadas con `password_hash()`; sesión con cookie `HttpOnly`.
- Después de 8 intentos fallidos desde la misma IP hay que esperar 15 minutos.
- Con la casilla **Mantener la sesión iniciada en este dispositivo** marcada, ese
  celular o computadora no vuelve a pedir contraseña mientras se use al menos una
  vez cada 90 días. Tocar **Salir** hace que ese dispositivo deje de estar recordado.
- Sin la casilla, la sesión se cierra al cerrar la app o a las 12 horas sin uso.
- No marques la casilla en un dispositivo compartido.
- Usá el panel siempre por `https://`.
