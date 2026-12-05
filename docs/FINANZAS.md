# Panel de Finanzas (solo administradores)

Panel privado para llevar los servicios que paga la iglesia: nombre, número de
referencia, último pago, vencimiento y una tilde para marcar cada uno como pagado.

- **Dirección:** `https://tudominio.com/admin/`
- **Quién entra:** solo usuarios con rol `admin`, con email y contraseña.

## Puesta en marcha (una sola vez)

1. **Subí los archivos** al hosting: carpeta `admin/`, `css/admin.css` y `js/admin.js`.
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

## Seguridad

- Contraseñas guardadas con `password_hash()`; sesión con cookie `HttpOnly`.
- Después de 8 intentos fallidos desde la misma IP hay que esperar 15 minutos.
- La sesión se cierra sola a las 12 horas sin uso.
- Usá el panel siempre por `https://`.
