/* =========================================
   Panel de administración — Finanzas
   Ingreso y tablero de servicios/pagos (habla con admin/api.php).
   ========================================= */
(function () {
  'use strict';

  var MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  var MES_CORTO = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
  var GRUPOS = ['Vencido', 'Vence en los próximos 7 días', 'Más adelante', 'Ya pagado'];

  var $ = function (id) { return document.getElementById(id); };
  var csrf = (document.querySelector('meta[name="csrf"]') || {}).content || '';

  function api(accion, cuerpo, consulta) {
    var opciones = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (cuerpo) {
      opciones.method = 'POST';
      opciones.headers['Content-Type'] = 'application/json';
      opciones.headers['X-CSRF-Token'] = csrf;
      opciones.body = JSON.stringify(cuerpo);
    }
    return fetch('api.php?accion=' + accion + (consulta || ''), opciones)
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (r.status === 401 && accion !== 'login') { location.reload(); }
          if (!r.ok || !d.ok) { throw new Error(d.error || 'No pudimos conectar con el servidor. Revisá tu conexión.'); }
          return d;
        });
      }, function () {
        throw new Error('No pudimos conectar con el servidor. Revisá tu conexión.');
      });
  }

  /* ================= Ingreso ================= */
  var login = $('login');
  if (login) {
    var errorLogin = $('login-error');
    $('ver-clave').addEventListener('click', function () {
      var campo = $('password');
      var ver = campo.type === 'password';
      campo.type = ver ? 'text' : 'password';
      this.textContent = ver ? 'Ocultar' : 'Ver';
      this.setAttribute('aria-pressed', String(ver));
    });
    login.addEventListener('submit', function (e) {
      e.preventDefault();
      var email = $('email').value.trim();
      var password = $('password').value;
      errorLogin.hidden = true;
      if (!email || !password) {
        errorLogin.textContent = 'Completá tu email y tu contraseña.';
        errorLogin.hidden = false;
        return;
      }
      var boton = $('login-btn');
      boton.disabled = true;
      boton.textContent = 'Ingresando…';
      api('login', { email: email, password: password, recordar: $('recordar').checked }).then(function () {
        location.reload();
      }).catch(function (err) {
        errorLogin.textContent = err.message;
        errorLogin.hidden = false;
        boton.disabled = false;
        boton.textContent = 'Ingresar';
      });
    });
    return;
  }

  if (!$('lista')) { return; }

  /* ================= Tablero ================= */
  var estado = { periodo: null, hoy: null, servicios: [], primerPagoAnterior: null };

  function esc(t) {
    return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function partes(fecha) { var p = fecha.split('-'); return { a: +p[0], m: +p[1], d: +p[2] }; }
  function aUTC(fecha) { var p = partes(fecha); return Date.UTC(p.a, p.m - 1, p.d); }
  function diasEntre(desde, hasta) { return Math.round((aUTC(hasta) - aUTC(desde)) / 86400000); }
  function corta(fecha) { if (!fecha) { return 'Sin pagos'; } var p = partes(fecha); return p.d + ' ' + MES_CORTO[p.m - 1]; }
  function nombreMes(periodo) { var p = periodo.split('-'); return MESES[+p[1] - 1] + ' ' + p[0]; }
  function soloMes(periodo) { return MESES[+periodo.split('-')[1] - 1]; }
  function moverMes(periodo, delta) {
    var p = periodo.split('-');
    var f = new Date(Date.UTC(+p[0], +p[1] - 1 + delta, 1));
    return f.getUTCFullYear() + '-' + String(f.getUTCMonth() + 1).padStart(2, '0');
  }

  /* 0 vencido · 1 vence pronto · 2 más adelante · 3 pagado */
  function grupo(s) {
    if (s.pagado_en) { return 3; }
    var d = diasEntre(estado.hoy, s.vencimiento);
    return d < 0 ? 0 : (d <= 7 ? 1 : 2);
  }
  function etiqueta(s) {
    if (s.pagado_en) { return 'Pagado'; }
    var d = diasEntre(estado.hoy, s.vencimiento);
    if (d < -1) { return 'Venció hace ' + (-d) + ' días'; }
    if (d === -1) { return 'Venció ayer'; }
    if (d === 0) { return 'Vence hoy'; }
    if (d === 1) { return 'Vence mañana'; }
    if (d <= 7) { return 'Vence en ' + d + ' días'; }
    return 'Pendiente';
  }

  var toastTimer;
  function toast(texto) {
    var t = $('toast');
    t.textContent = texto;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.hidden = true; }, Math.max(3200, texto.length * 70));
  }

  function cargar(periodo) {
    return api('mes', null, periodo ? '&periodo=' + periodo : '').then(function (d) {
      estado.periodo = d.periodo;
      estado.hoy = d.hoy;
      estado.servicios = d.servicios;
      estado.primerPagoAnterior = d.primer_pago_anterior;
      pintar();
    }).catch(function (err) {
      $('titulo').textContent = 'No pudimos cargar los servicios';
      toast(err.message);
    });
  }

  function pintar() {
    var lista = estado.servicios.map(function (s) { return Object.assign({}, s, { g: grupo(s) }); });
    lista.sort(function (a, b) { return a.g - b.g || a.vencimiento.localeCompare(b.vencimiento) || a.nombre.localeCompare(b.nombre); });

    var total = lista.length;
    var cuenta = [0, 0, 0, 0];
    lista.forEach(function (s) { cuenta[s.g]++; });
    var pagados = cuenta[3];
    var faltan = total - pagados;
    var esEsteMes = estado.periodo === estado.hoy.slice(0, 7);

    $('mes-nombre').textContent = nombreMes(estado.periodo);
    $('mes-hoy').hidden = esEsteMes;
    document.title = 'Finanzas · ' + nombreMes(estado.periodo);

    var titulo;
    if (!total) { titulo = 'Todavía no hay servicios en ' + soloMes(estado.periodo); }
    else if (!faltan) { titulo = esEsteMes ? 'Todo pagado este mes' : 'Todo pagado en ' + soloMes(estado.periodo); }
    else if (esEsteMes) { titulo = faltan === 1 ? 'Te falta 1 pago este mes' : 'Te faltan ' + faltan + ' pagos este mes'; }
    else { titulo = faltan === 1 ? 'Falta 1 pago de ' + soloMes(estado.periodo) : 'Faltan ' + faltan + ' pagos de ' + soloMes(estado.periodo); }
    $('titulo').textContent = titulo;

    var pct = total ? Math.round(pagados / total * 100) : 0;
    $('barra-in').style.width = pct + '%';
    $('barra').setAttribute('aria-valuenow', pct);
    $('progreso-texto').textContent = total ? pagados + ' de ' + total + ' pagados' : '';

    $('resumen').innerHTML = total
      ? '<div class="t0"><strong>' + cuenta[0] + '</strong><span>Vencidos</span></div>' +
        '<div class="t1"><strong>' + cuenta[1] + '</strong><span>Vencen en 7 días</span></div>' +
        '<div><strong>' + cuenta[2] + '</strong><span>Más adelante</span></div>'
      : '';
    $('resumen').hidden = !total;

    var html = '';
    if (!total) {
      html = '<div class="vacio"><strong>Cargá tu primer servicio</strong>' +
        '<span>Tocá “Agregar servicio” y completá nombre, número de referencia y vencimiento. Después solo tenés que tildarlo cuando lo pagues.</span></div>';
    }
    lista.forEach(function (s, i) {
      if (i === 0 || lista[i - 1].g !== s.g) {
        html += '<h2 class="grupo-titulo g' + s.g + '">' + GRUPOS[s.g] + ' · ' + cuenta[s.g] + '</h2>';
      }
      var nombre = esc(s.nombre);
      html += '<article class="svc g' + s.g + '" data-id="' + s.id + '">' +
        '<label class="svc-check"><input type="checkbox" data-pagar ' + (s.pagado_en ? 'checked ' : '') +
          'aria-label="Marcar ' + nombre + ' como pagado"></label>' +
        '<div class="svc-cuerpo">' +
          '<div class="svc-arriba"><h3>' + nombre + (s.detalle ? ' <span>· ' + esc(s.detalle) + '</span>' : '') + '</h3>' +
            '<span class="pill">' + etiqueta(s) + '</span></div>' +
          '<dl class="svc-datos">' +
            '<div class="ancho"><dt>N° de referencia</dt><dd>' + (s.referencia
              ? '<button type="button" class="ref" data-copiar="' + esc(s.referencia) + '" title="Tocá para copiar">' + esc(s.referencia) + '</button>'
              : '<span class="muted">Sin cargar</span>') + '</dd></div>' +
            '<div><dt>Último pago</dt><dd>' + corta(s.ultimo_pago) + '</dd></div>' +
            '<div><dt>Vencimiento</dt><dd class="vence">' + corta(s.vencimiento) + '</dd></div>' +
          '</dl>' +
        '</div>' +
        '<button type="button" class="btn-icono" data-editar aria-label="Editar ' + nombre + '">' +
          '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>' +
        '</button>' +
      '</article>';
    });
    $('lista').innerHTML = html;

    pintarRecordatorio(lista, faltan, cuenta, esEsteMes);
    pintarCalendario(lista);
  }

  function pintarRecordatorio(lista, faltan, cuenta, esEsteMes) {
    var caja = $('recordatorio');
    if (!esEsteMes || !lista.length) { caja.hidden = true; return; }
    caja.hidden = false;
    caja.classList.toggle('listo', !faltan);

    var titulo, texto;
    var anterior = soloMes(moverMes(estado.periodo, -1));
    if (!faltan) {
      titulo = 'Todo al día.';
      texto = 'Ya pagaste los ' + lista.length + ' servicios de ' + soloMes(estado.periodo) + '.';
    } else {
      var proximo = lista.filter(function (s) { return s.g !== 3; })[0];
      var pasoUnMes = estado.primerPagoAnterior && diasEntre(estado.primerPagoAnterior, estado.hoy) >= 28;
      if (cuenta[0]) {
        titulo = cuenta[0] === 1 ? 'Tenés 1 servicio vencido sin pagar.' : 'Tenés ' + cuenta[0] + ' servicios vencidos sin pagar.';
      } else if (pasoUnMes) {
        titulo = 'Ya pasó un mes desde que pagaste las facturas de ' + anterior + '.';
      } else if (cuenta[1]) {
        titulo = cuenta[1] === 1 ? 'Hay 1 servicio por vencer esta semana.' : 'Hay ' + cuenta[1] + ' servicios por vencer esta semana.';
      } else {
        titulo = 'Todavía hay pagos pendientes.';
      }
      texto = (faltan === 1 ? 'Te falta 1 pago' : 'Te faltan ' + faltan + ' pagos') + ' de ' + soloMes(estado.periodo) +
        '. El más próximo: ' + proximo.nombre + ', ' + corta(proximo.vencimiento) + '.';
    }
    $('recordatorio-titulo').textContent = titulo;
    $('recordatorio-texto').textContent = texto;
  }

  function pintarCalendario(lista) {
    var p = estado.periodo.split('-');
    var anio = +p[0], mes = +p[1];
    var dias = new Date(Date.UTC(anio, mes, 0)).getUTCDate();
    var primero = (new Date(Date.UTC(anio, mes - 1, 1)).getUTCDay() + 6) % 7; // lunes = 0
    var porDia = {};
    lista.forEach(function (s) {
      var f = partes(s.vencimiento);
      if (f.a !== anio || f.m !== mes) { return; }
      var d = porDia[f.d] || (porDia[f.d] = { g: 3, nombres: [] });
      d.g = Math.min(d.g, s.g);
      d.nombres.push(s.nombre);
    });
    var hoy = partes(estado.hoy);
    var html = '';
    for (var i = 0; i < primero; i++) { html += '<span aria-hidden="true"></span>'; }
    for (var n = 1; n <= dias; n++) {
      var d = porDia[n];
      var clases = (d ? 't' + d.g : '') + (hoy.a === anio && hoy.m === mes && hoy.d === n ? ' hoy' : '');
      html += '<span class="' + clases + '"' + (d ? ' title="' + esc(d.nombres.join(', ')) + '"' : '') + '>' + n + '</span>';
    }
    $('cal').innerHTML = html;
    $('cal-titulo').textContent = 'Vencimientos de ' + soloMes(estado.periodo);
  }

  /* ---------- Acciones sobre la lista ---------- */
  function buscar(el) {
    var id = +el.closest('.svc').dataset.id;
    return estado.servicios.filter(function (s) { return s.id === id; })[0];
  }

  $('lista').addEventListener('change', function (e) {
    if (!e.target.matches('[data-pagar]')) { return; }
    var s = buscar(e.target);
    var antes = { pagado_en: s.pagado_en, ultimo_pago: s.ultimo_pago };
    var pagado = e.target.checked;
    s.pagado_en = pagado ? estado.hoy : null;
    if (pagado) { s.ultimo_pago = estado.hoy; }
    pintar();
    api('marcar', { servicio_id: s.id, periodo: estado.periodo, pagado: pagado }).then(function () {
      if (pagado) { toast(s.nombre + ' quedó como pagado.'); }
      else { cargar(estado.periodo); }
    }).catch(function (err) {
      s.pagado_en = antes.pagado_en;
      s.ultimo_pago = antes.ultimo_pago;
      pintar();
      toast(err.message);
    });
  });

  $('lista').addEventListener('click', function (e) {
    var copiar = e.target.closest('[data-copiar]');
    if (copiar) {
      var texto = copiar.dataset.copiar;
      (navigator.clipboard ? navigator.clipboard.writeText(texto) : Promise.reject()).then(function () {
        toast('Número de referencia copiado.');
      }).catch(function () {
        var r = document.createRange();
        r.selectNodeContents(copiar);
        var sel = getSelection();
        sel.removeAllRanges();
        sel.addRange(r);
      });
      return;
    }
    var editar = e.target.closest('[data-editar]');
    if (editar) { abrirFormulario(buscar(editar)); }
  });

  /* ---------- Mes ---------- */
  $('mes-ant').addEventListener('click', function () { cargar(moverMes(estado.periodo, -1)); });
  $('mes-sig').addEventListener('click', function () { cargar(moverMes(estado.periodo, 1)); });
  $('mes-hoy').addEventListener('click', function () { cargar(); });

  /* ---------- Alta y edición ---------- */
  var dlg = $('dlg');
  var form = $('form-servicio');
  var enEdicion = null;
  var confirmaBorrado = false;

  /* s: servicio a editar (o null para uno nuevo). previo: datos leídos de una factura. */
  function abrirFormulario(s, previo) {
    enEdicion = s || null;
    confirmaBorrado = false;
    form.reset();
    $('form-error').hidden = true;
    $('dlg-titulo').textContent = s ? 'Editar servicio' : 'Agregar servicio';
    $('f-borrar').hidden = !s;
    $('f-borrar').textContent = 'Eliminar';
    $('f-venc-label').textContent = 'Vencimiento de ' + soloMes(estado.periodo);

    var p = estado.periodo.split('-');
    var ultimo = new Date(Date.UTC(+p[0], +p[1], 0)).getUTCDate();
    var venc = $('f-vencimiento');
    venc.min = estado.periodo + '-01';
    venc.max = estado.periodo + '-' + String(ultimo).padStart(2, '0');

    if (s) {
      $('f-nombre').value = s.nombre;
      $('f-detalle').value = s.detalle || '';
      $('f-referencia').value = s.referencia || '';
      venc.value = s.vencimiento;
    } else {
      venc.value = estado.periodo === estado.hoy.slice(0, 7) ? estado.hoy : venc.min;
    }
    $('form-nota').hidden = true;
    if (previo) {
      if (previo.nombre && !s) { $('f-nombre').value = previo.nombre; }
      if (previo.detalle && !(s && s.detalle)) { $('f-detalle').value = previo.detalle; }
      if (previo.referencia) { $('f-referencia').value = previo.referencia; }
      if (previo.vencimiento) { venc.value = previo.vencimiento; }
      $('form-nota').textContent = previo.nota;
      $('form-nota').hidden = false;
    }
    if (dlg.showModal) { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
  }
  function cerrarFormulario() { if (dlg.close) { dlg.close(); } else { dlg.removeAttribute('open'); } }

  function errorFormulario(texto) {
    $('form-error').textContent = texto;
    $('form-error').hidden = false;
  }

  $('agregar').addEventListener('click', function () { abrirFormulario(null); });
  $('f-cancelar').addEventListener('click', cerrarFormulario);
  dlg.addEventListener('click', function (e) { if (e.target === dlg) { cerrarFormulario(); } });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var datos = {
      id: enEdicion ? enEdicion.id : null,
      periodo: estado.periodo,
      nombre: $('f-nombre').value.trim(),
      detalle: $('f-detalle').value.trim(),
      referencia: $('f-referencia').value.trim(),
      vencimiento: $('f-vencimiento').value
    };
    if (datos.nombre.length < 2) { errorFormulario('Escribí el nombre del servicio.'); $('f-nombre').focus(); return; }
    if (!datos.vencimiento) { errorFormulario('Elegí la fecha de vencimiento.'); $('f-vencimiento').focus(); return; }

    var boton = $('f-guardar');
    boton.disabled = true;
    api('guardar_servicio', datos).then(function () {
      cerrarFormulario();
      toast(enEdicion ? 'Cambios guardados.' : 'Servicio agregado.');
      return cargar(estado.periodo);
    }).catch(function (err) {
      errorFormulario(err.message);
    }).then(function () { boton.disabled = false; });
  });

  $('f-borrar').addEventListener('click', function () {
    if (!confirmaBorrado) {
      confirmaBorrado = true;
      this.textContent = '¿Seguro? Tocá de nuevo';
      return;
    }
    var boton = this;
    boton.disabled = true;
    api('borrar_servicio', { id: enEdicion.id }).then(function () {
      cerrarFormulario();
      toast('Servicio eliminado. Los pagos ya hechos quedan en el historial.');
      return cargar(estado.periodo);
    }).catch(function (err) {
      errorFormulario(err.message);
    }).then(function () { boton.disabled = false; });
  });

  /* ---------- Preparar una foto o PDF para leer con Claude ---------- */
  var MAX_LADO = 2000;            // px del lado más largo: alcanza para leer letra chica
  var MAX_PDF = 4 * 1024 * 1024;  // 4 MB

  var leerComoBase64 = function (archivo) {
    return new Promise(function (ok, mal) {
      var lector = new FileReader();
      lector.onload = function () { ok(String(lector.result).split(',')[1] || ''); };
      lector.onerror = function () { mal(new Error('No pudimos abrir el archivo.')); };
      lector.readAsDataURL(archivo);
    });
  };

  /* Achica la foto en el celular antes de subirla: sube más rápido y cuesta menos leerla. */
  var prepararArchivo = function (archivo) {
    if (archivo.type === 'application/pdf') {
      if (archivo.size > MAX_PDF) { return Promise.reject(new Error('El PDF pesa más de 4 MB. Sacale una foto a la factura.')); }
      return leerComoBase64(archivo).then(function (b) { return { archivo: b, tipo: 'application/pdf' }; });
    }
    return new Promise(function (ok, mal) {
      var url = URL.createObjectURL(archivo);
      var img = new Image();
      img.onload = function () {
        var escala = Math.min(1, MAX_LADO / Math.max(img.naturalWidth, img.naturalHeight));
        var lienzo = document.createElement('canvas');
        lienzo.width = Math.round(img.naturalWidth * escala);
        lienzo.height = Math.round(img.naturalHeight * escala);
        lienzo.getContext('2d').drawImage(img, 0, 0, lienzo.width, lienzo.height);
        URL.revokeObjectURL(url);
        ok({ archivo: lienzo.toDataURL('image/jpeg', 0.85).split(',')[1], tipo: 'image/jpeg' });
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        mal(new Error('No pudimos abrir esa imagen. Probá sacando la foto de nuevo.'));
      };
      img.src = url;
    });
  };

  /* ---------- Cargar con foto de la factura ---------- */
  var botonFactura = $('leer-factura');
  if (botonFactura) {
    var soloLetrasYNumeros = function (t) { return String(t || '').toLowerCase().replace(/[^a-z0-9]/g, ''); };

    var aplicarFactura = function (f) {
      if (!f.es_factura) {
        toast('No reconocí una factura en ese archivo. Probá con otra foto, con buena luz y sin recortar.');
        return;
      }
      var destino = f.vencimiento ? f.vencimiento.slice(0, 7) : estado.periodo;
      var cambio = destino !== estado.periodo;
      return (cambio ? cargar(destino) : Promise.resolve()).then(function () {
        var nota = 'Datos leídos de la factura. Revisalos antes de guardar.';
        var vencimiento = f.vencimiento;
        if (estado.periodo !== destino) {
          vencimiento = '';
          nota += ' No pude ubicar el vencimiento en un mes del panel: elegilo a mano.';
        } else if (cambio) {
          nota += ' Vence en ' + nombreMes(destino) + ', así que te llevé a ese mes.';
        } else if (!vencimiento) {
          nota += ' No encontré la fecha de vencimiento: elegila a mano.';
        }
        if (f.notas) { nota += ' ' + f.notas; }

        // Si el servicio ya está cargado en ese mes, se actualiza en vez de duplicarlo.
        var ref = soloLetrasYNumeros(f.referencia);
        var nombre = f.servicio.trim().toLowerCase();
        var existente = estado.servicios.filter(function (s) {
          return (ref && soloLetrasYNumeros(s.referencia) === ref) || (nombre && s.nombre.trim().toLowerCase() === nombre);
        })[0];
        if (existente) { nota = 'Este servicio ya estaba cargado: se va a actualizar. ' + nota; }

        abrirFormulario(existente || null, {
          nombre: f.servicio, detalle: f.empresa, referencia: f.referencia, vencimiento: vencimiento, nota: nota
        });
      });
    };

    var entradaArchivo = $('archivo-factura');
    botonFactura.addEventListener('click', function () { entradaArchivo.click(); });
    entradaArchivo.addEventListener('change', function () {
      var archivo = entradaArchivo.files[0];
      entradaArchivo.value = '';
      if (!archivo) { return; }
      var textoBoton = $('leer-factura-texto');
      var original = textoBoton.textContent;
      botonFactura.disabled = true;
      textoBoton.textContent = 'Leyendo la factura…';
      prepararArchivo(archivo).then(function (datos) {
        return api('leer_factura', datos);
      }).then(function (d) {
        return aplicarFactura(d.factura);
      }).catch(function (err) {
        toast(err.message);
      }).then(function () {
        botonFactura.disabled = false;
        textoBoton.textContent = original;
      });
    });
  }

  /* ---------- Salir ---------- */
  $('salir').addEventListener('click', function () {
    api('logout', {}).then(function () { location.reload(); }, function () { location.reload(); });
  });

  /* ---------- Pestañas: Servicios / Diezmos y ofrendas ---------- */
  window.RenacerAdmin = {
    $: $, api: api, esc: esc, toast: toast, prepararArchivo: prepararArchivo,
    MESES: MESES, MES_CORTO: MES_CORTO, nombreMes: nombreMes, soloMes: soloMes, moverMes: moverMes,
    alMostrar: {}
  };
  function mostrarVista() {
    var vista = location.hash === '#ingresos' ? 'ingresos' : 'servicios';
    $('vista-servicios').hidden = vista !== 'servicios';
    $('vista-ingresos').hidden = vista !== 'ingresos';
    Array.prototype.forEach.call(document.querySelectorAll('.pestanas a'), function (a) {
      if (a.dataset.vista === vista) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
    });
    if (vista === 'servicios') { document.title = estado.periodo ? 'Finanzas · ' + nombreMes(estado.periodo) : document.title; }
    if (window.RenacerAdmin.alMostrar[vista]) { window.RenacerAdmin.alMostrar[vista](); }
    window.scrollTo(0, 0);
  }
  window.addEventListener('hashchange', mostrarVista);
  document.addEventListener('DOMContentLoaded', mostrarVista);

  cargar();
})();
