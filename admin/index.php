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
$c           = $configurado ? (fin_config()['facturas_correo'] ?? null) : null;
$leeCorreo   = $leeFacturas && is_array($c) && !empty($c['host']) && !empty($c['usuario']) && !empty($c['clave']);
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
  <link rel="stylesheet" href="../css/admin.css?v=7" />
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
      <nav class="pestanas" aria-label="Secciones">
        <a href="#servicios" data-vista="servicios">Servicios</a>
        <a href="#ingresos" data-vista="ingresos">Diezmos y ofrendas</a>
      </nav>
      <span class="chip-admin">Solo administradores</span>
      <button class="btn btn-fantasma btn-chico" type="button" id="salir" title="<?= fin_e($admin['email']) ?>">Salir</button>
    </div>
  </header>

  <div class="pagina" id="vista-servicios">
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
<?php if ($leeCorreo): ?>
        <button class="btn btn-fantasma" type="button" id="revisar-correo">Revisar la casilla de facturas</button>
<?php endif; ?>
      </div>

      <section class="tarjeta recibidas" id="recibidas" hidden>
        <p class="eyebrow">Llegaron por email</p>
        <p class="muted chico">No pude asociarlas solas a un servicio. Revisalas y agregalas, o descartalas.</p>
        <div class="lista" id="recibidas-lista"></div>
      </section>

      <div id="lista" class="lista" aria-live="polite"></div>
    </main>

    <aside class="lateral">
      <section class="tarjeta recordatorio" id="recordatorio" hidden>
        <p class="eyebrow">Recordatorio</p>
        <p class="recordatorio-titulo" id="recordatorio-titulo"></p>
        <p id="recordatorio-texto"></p>
      </section>

      <section class="tarjeta" id="gasto" hidden>
        <p class="eyebrow" id="gasto-titulo">Gasto del mes</p>
        <div class="torta">
          <div class="dona" id="gasto-dona"></div>
          <ul class="ley" id="gasto-ley"></ul>
        </div>
        <p class="muted chico" id="gasto-nota"></p>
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

  <div class="pagina" id="vista-ingresos" hidden>
    <main class="principal" id="i-v-mes">
      <div class="mes">
        <button class="btn-icono" type="button" id="i-mes-ant" aria-label="Mes anterior"><svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M15 6l-6 6 6 6"/></svg></button>
        <span class="mes-nombre" id="i-mes-nombre" aria-live="polite">&nbsp;</span>
        <button class="btn-icono" type="button" id="i-mes-sig" aria-label="Mes siguiente"><svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg></button>
        <button class="btn btn-fantasma btn-chico" type="button" id="i-mes-hoy" hidden>Ir a este mes</button>
      </div>

      <div>
        <p class="eyebrow">Diezmos y ofrendas del mes</p>
        <h1 id="i-total">Cargando…</h1>
        <p class="muted" id="i-canales"></p>
        <p class="muted" id="i-comparacion"></p>
      </div>

      <div class="resumen" id="i-resumen"></div>

      <div class="acciones">
<?php if ($leeFacturas): ?>
        <button class="btn btn-primario" type="button" id="i-foto-dia">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
          <span>Cargar cuaderno o planilla con fotos</span>
        </button>
        <button class="btn btn-fantasma" type="button" id="i-foto-mp"><span>Subir resumen de Mercado Pago</span></button>
        <input type="file" id="i-archivo" accept="image/*,application/pdf" multiple hidden />
<?php endif; ?>
        <button class="btn btn-fantasma" type="button" id="i-agregar">+ Cargar un día a mano</button>
      </div>
      <p class="nota" id="i-leyendo" role="status" hidden></p>

      <h2 class="grupo-titulo g2">Reuniones</h2>
      <div class="lista" id="i-dias"></div>

      <h2 class="grupo-titulo g2">Digital</h2>
      <div class="lista" id="i-mp"></div>

      <section class="tarjeta" aria-labelledby="i-graf-titulo">
        <h2 id="i-graf-titulo">Últimos 12 meses</h2>
        <div class="leyenda">
          <span><i class="c-diezmo"></i> Diezmos</span>
          <span><i class="c-ofrenda"></i> Ofrendas</span>
          <span><i class="c-mision"></i> Misiones</span>
          <span><i class="c-otro"></i> Sin detalle</span>
        </div>
        <div class="grafico" id="i-grafico"></div>
        <p class="lectura" id="i-lectura" aria-live="polite"></p>
      </section>
    </main>

    <main class="principal" id="i-v-detalle" hidden>
      <div><button class="btn btn-fantasma btn-chico" type="button" id="i-volver">‹ Volver al mes</button></div>
      <div>
        <p class="eyebrow" id="i-d-eyebrow"></p>
        <h1 id="i-d-total"></h1>
        <p class="muted" id="i-d-sub"></p>
      </div>
      <p class="control" id="i-d-control" hidden></p>
      <div class="lista" id="i-d-bloques"></div>
      <div class="acciones">
<?php if ($leeFacturas): ?>
        <button class="btn btn-fantasma" type="button" id="i-d-foto"></button>
<?php endif; ?>
        <button class="btn btn-fantasma" type="button" id="i-d-agregar">+ Agregar a mano</button>
        <button class="btn btn-peligro" type="button" id="i-d-borrar"></button>
      </div>
    </main>

    <aside class="lateral" id="i-lateral">
      <section class="tarjeta">
        <h2>Crecimiento</h2>
        <dl class="crecimiento" id="i-crecimiento"></dl>
      </section>

      <section class="tarjeta">
        <h2>Mes por mes</h2>
        <div class="tabla-caja">
          <table class="tabla" id="i-tabla"></table>
        </div>
      </section>
    </aside>
  </div>

  <dialog id="i-dlg" aria-labelledby="i-dlg-titulo">
    <form id="i-form" novalidate>
      <h2 id="i-dlg-titulo">Cargar un día</h2>
      <p class="nota" id="i-nota" hidden></p>
      <div class="fila-campos" id="i-cab-dia">
        <label class="campo" for="i-fecha"><span>Fecha de la reunión</span><input type="date" id="i-fecha" /></label>
        <label class="campo" for="i-cuaderno"><span>Total del cuaderno ($) <em>(opcional)</em></span><input type="text" id="i-cuaderno" inputmode="decimal" autocomplete="off" placeholder="0" /></label>
      </div>
      <div id="i-filas" class="filas"></div>
      <button class="btn btn-fantasma" type="button" id="i-otra">+ Agregar otro renglón</button>
      <p class="control" id="i-suma" hidden></p>
      <p class="error" id="i-error" role="alert" hidden></p>
      <div class="dlg-acciones">
        <button class="btn btn-peligro" type="button" id="i-borrar" hidden>Eliminar</button>
        <span class="espacio"></span>
        <button class="btn btn-fantasma" type="button" id="i-cancelar">Cancelar</button>
        <button class="btn btn-primario" type="submit" id="i-guardar">Guardar</button>
      </div>
    </form>
  </dialog>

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
      <label class="campo" for="f-monto">
        <span id="f-monto-label">Monto de este mes ($) <em>(opcional)</em></span>
        <input id="f-monto" name="monto" type="text" inputmode="decimal" autocomplete="off" placeholder="0" />
      </label>

      <section class="factura" id="f-factura" hidden aria-live="polite">
        <div class="factura-cab">
          <h3 id="f-factura-titulo">Factura</h3>
          <a id="f-factura-ver" href="#" target="_blank" rel="noopener">Ver la factura</a>
        </div>
        <p class="muted" id="f-qr-estado"></p>
        <div id="f-qr"></div>
      </section>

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
  <script src="../js/admin.js?v=7"></script>
<?php if ($admin): ?>
  <script src="../js/admin-qr.js?v=1"></script>
  <script src="../js/admin-ingresos.js?v=3"></script>
<?php endif; ?>
</body>
</html>
