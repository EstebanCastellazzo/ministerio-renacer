<?php
/**
 * Panel de administración — Finanzas.
 * Sin sesión muestra el ingreso con email y contraseña; con sesión de admin, el panel.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$configurado = fin_config() !== null;
$admin       = $configurado ? fin_admin() : null;
$leeFacturas = $configurado && !empty(fin_config()['anthropic_key']) && function_exists('curl_init');
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="robots" content="noindex, nofollow" />
  <meta name="theme-color" content="#0F0F23" />
  <link rel="manifest" href="manifest.webmanifest" />
  <link rel="apple-touch-icon" href="../img/admin-icono-180.png" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-title" content="Finanzas" />
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
  <title>Finanzas · Ministerio Cristiano Renacer</title>
<?php if ($admin): ?>
  <meta name="csrf" content="<?= fin_e(fin_csrf()) ?>" />
<?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="../css/admin.css?v=3" />
</head>
<body>
<?php if (!$configurado): ?>

  <main class="login">
    <div class="login-card">
      <p class="eyebrow">Ministerio Cristiano Renacer</p>
      <h1>Hay que revisar config.php</h1>
      <p class="error"><?= fin_e(fin_config_error()) ?></p>
      <p class="muted">Abrí <code>config.php</code> en el hosting y comparalo con <code>config.ejemplo.php</code>: cada línea termina con coma y los valores van entre comillas simples.</p>
    </div>
  </main>

<?php elseif (!$admin): ?>

  <main class="login">
    <form class="login-card" id="login" novalidate>
      <p class="eyebrow">Ministerio Cristiano Renacer</p>
      <h1>Administración</h1>
      <p class="muted">Ingresá con tu email y contraseña. Solo para administradores.</p>

      <label class="campo" for="email">
        <span>Email</span>
        <input id="email" name="email" type="email" autocomplete="username" inputmode="email" autocapitalize="none" spellcheck="false" required />
      </label>

      <label class="campo" for="password">
        <span>Contraseña</span>
        <span class="clave">
          <input id="password" name="password" type="password" autocomplete="current-password" required />
          <button type="button" id="ver-clave" aria-pressed="false">Ver</button>
        </span>
      </label>

      <label class="casilla" for="recordar">
        <input id="recordar" name="recordar" type="checkbox" checked />
        <span>Mantener la sesión iniciada en este dispositivo</span>
      </label>

      <p class="error" id="login-error" role="alert" hidden></p>
      <button class="btn btn-primario" type="submit" id="login-btn">Ingresar</button>
      <a class="volver" href="../">Volver al sitio</a>
    </form>
  </main>

<?php else: ?>

  <header class="barra">
    <div class="barra-in">
      <a class="marca" href="../">Renacer</a>
      <span class="seccion">Finanzas</span>
      <span class="chip-admin">Solo administradores</span>
      <button class="btn btn-fantasma btn-chico" type="button" id="salir" title="<?= fin_e($admin['email']) ?>">Salir</button>
    </div>
  </header>

  <div class="pagina">
    <main class="principal">
      <div class="mes">
        <button class="btn-icono" type="button" id="mes-ant" aria-label="Mes anterior">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M15 6l-6 6 6 6"/></svg>
        </button>
        <span class="mes-nombre" id="mes-nombre" aria-live="polite">&nbsp;</span>
        <button class="btn-icono" type="button" id="mes-sig" aria-label="Mes siguiente">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg>
        </button>
        <button class="btn btn-fantasma btn-chico" type="button" id="mes-hoy" hidden>Ir a este mes</button>
      </div>

      <h1 id="titulo">Cargando…</h1>

      <div class="progreso">
        <div class="progreso-barra" role="progressbar" aria-label="Servicios pagados" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="barra"><span id="barra-in"></span></div>
        <span class="progreso-texto" id="progreso-texto"></span>
      </div>

      <div class="resumen" id="resumen"></div>

      <div class="acciones">
        <button class="btn btn-primario" type="button" id="agregar">+ Agregar servicio</button>
<?php if ($leeFacturas): ?>
        <button class="btn btn-fantasma" type="button" id="leer-factura">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
          <span id="leer-factura-texto">Cargar con foto de la factura</span>
        </button>
        <input type="file" id="archivo-factura" accept="image/*,application/pdf" hidden />
<?php endif; ?>
      </div>

      <div id="lista" class="lista" aria-live="polite"></div>
    </main>

    <aside class="lateral">
      <section class="tarjeta recordatorio" id="recordatorio" hidden>
        <p class="eyebrow">Recordatorio</p>
        <p class="recordatorio-titulo" id="recordatorio-titulo"></p>
        <p id="recordatorio-texto"></p>
      </section>

      <section class="tarjeta">
        <h2 id="cal-titulo">Vencimientos</h2>
        <div class="cal-dias" aria-hidden="true"><span>L</span><span>M</span><span>M</span><span>J</span><span>V</span><span>S</span><span>D</span></div>
        <div class="cal" id="cal"></div>
        <div class="leyenda">
          <span><i class="t0"></i> Vencido</span>
          <span><i class="t1"></i> Por vencer</span>
          <span><i class="t2"></i> Más adelante</span>
          <span><i class="t3"></i> Pagado</span>
        </div>
      </section>

      <section class="tarjeta">
        <h2>Cuándo te avisa</h2>
        <ul class="avisos">
          <li>Cuando pasa un mes desde que pagaste las facturas del mes anterior.</li>
          <li>Cuando a un servicio le faltan 7 días o menos para vencer.</li>
          <li>Cuando un servicio venció y sigue sin pagar.</li>
        </ul>
        <p class="muted chico">Los avisos aparecen acá, cada vez que abrís el panel.</p>
      </section>
    </aside>
  </div>

  <dialog id="dlg" aria-labelledby="dlg-titulo">
    <form id="form-servicio" novalidate>
      <h2 id="dlg-titulo">Agregar servicio</h2>
      <p class="nota" id="form-nota" hidden></p>

      <label class="campo" for="f-nombre">
        <span>Servicio</span>
        <input id="f-nombre" name="nombre" type="text" maxlength="80" placeholder="Luz" required />
      </label>
      <label class="campo" for="f-detalle">
        <span>Empresa o detalle <em>(opcional)</em></span>
        <input id="f-detalle" name="detalle" type="text" maxlength="80" placeholder="Edesur" />
      </label>
      <label class="campo" for="f-referencia">
        <span>N° de referencia o de cliente <em>(opcional)</em></span>
        <input id="f-referencia" name="referencia" type="text" maxlength="60" autocapitalize="characters" spellcheck="false" />
      </label>
      <label class="campo" for="f-vencimiento">
        <span id="f-venc-label">Vencimiento de este mes</span>
        <input id="f-vencimiento" name="vencimiento" type="date" required />
        <small class="muted">Los meses siguientes se cargan solos con el mismo día.</small>
      </label>

      <p class="error" id="form-error" role="alert" hidden></p>

      <div class="dlg-acciones">
        <button class="btn btn-peligro" type="button" id="f-borrar" hidden>Eliminar</button>
        <span class="espacio"></span>
        <button class="btn btn-fantasma" type="button" id="f-cancelar">Cancelar</button>
        <button class="btn btn-primario" type="submit" id="f-guardar">Guardar</button>
      </div>
    </form>
  </dialog>

  <div class="toast" id="toast" role="status" hidden></div>

<?php endif; ?>
  <script src="../js/admin.js?v=3"></script>
</body>
</html>
