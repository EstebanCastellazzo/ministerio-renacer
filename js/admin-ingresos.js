/* =========================================
   Panel de administración — Diezmos y ofrendas
   Una línea por cada reunión (lo físico, con detalle por persona) y una línea por mes
   para Mercado Pago. Resumen, gráfico de 12 meses y carga con fotos o PDF.
   Usa las utilidades que comparte js/admin.js (window.RenacerAdmin).
   ========================================= */
(function () {
  'use strict';

  var R = window.RenacerAdmin;
  if (!R || !document.getElementById('vista-ingresos')) { return; }
  var $ = R.$, api = R.api, esc = R.esc, toast = R.toast, pesos = R.pesos, pesosExactos = R.pesosExactos;

  var TIPOS = [
    { id: 'diezmo', uno: 'Diezmo', varios: 'Diezmos' },
    { id: 'ofrenda', uno: 'Ofrenda', varios: 'Ofrendas' },
    { id: 'mision', uno: 'Ofrenda misiones', varios: 'Misiones' },
    { id: 'otro', uno: 'Sin clasificar', varios: 'Sin detalle' }
  ];
  var DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
  var MAX_FILAS = 250;
  var MAX_ARCHIVOS = 4;

  var estado = { periodo: null, hoy: null, movimientos: [], cuadernos: {}, serie: [], acumulado: 0, anterior: 0, cargado: false };
  var vista = { tipo: 'mes', fecha: null };   // 'mes' | 'dia' (con fecha) | 'mp'

  var fmtEntero = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 });
  var fmtCorto = new Intl.NumberFormat('es-AR', { notation: 'compact', maximumFractionDigits: 1 });

  function utc(fecha) { var p = fecha.split('-'); return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])); }
  function fechaCorta(fecha) { var p = fecha.split('-'); return (+p[2]) + ' ' + R.MES_CORTO[+p[1] - 1]; }
  function fechaLarga(fecha) { var p = fecha.split('-'); return DIAS[utc(fecha).getUTCDay()] + ' ' + (+p[2]) + ' de ' + R.MESES[+p[1] - 1]; }
  function mesCorto(periodo) { var p = periodo.split('-'); return R.MES_CORTO[+p[1] - 1] + ' ' + p[0].slice(2); }
  function mayuscula(t) { return t.charAt(0).toUpperCase() + t.slice(1); }
  function tipo(id) { return TIPOS.filter(function (t) { return t.id === id; })[0] || TIPOS[3]; }
  function sumar(lista) { return lista.reduce(function (a, m) { return a + m.monto; }, 0); }
  function porTipo(lista) {
    var s = { diezmo: 0, ofrenda: 0, mision: 0, otro: 0 };
    lista.forEach(function (m) { s[m.tipo] += m.monto; });
    return s;
  }
  function desglose(s) {
    return TIPOS.filter(function (t) { return s[t.id]; }).map(function (t) { return t.varios + ' ' + pesos(s[t.id]); }).join(' · ');
  }
  /* El cuaderno manda: lo que dice de más respecto del detalle cargado cuenta como "sin detalle". */
  function restoDia(fecha, lista) {
    var cuaderno = estado.cuadernos[fecha];
    return cuaderno ? Math.max(0, Math.round((cuaderno - sumar(lista)) * 100) / 100) : 0;
  }
  function totalFisico() {
    var porDia = {};
    fisicos().forEach(function (m) { (porDia[m.fecha] || (porDia[m.fecha] = [])).push(m); });
    var total = sumar(fisicos());
    Object.keys(estado.cuadernos).forEach(function (f) { total += restoDia(f, porDia[f] || []); });
    return total;
  }
  function fisicos() { return estado.movimientos.filter(function (m) { return m.canal === 'fisico'; }); }
  function digitales() { return estado.movimientos.filter(function (m) { return m.canal === 'mp'; }); }

  /* ---------- Traer y pintar ---------- */
  function cargar(periodo) {
    return api('ingresos', null, periodo ? '&periodo=' + periodo : '').then(function (d) {
      estado.periodo = d.periodo;
      estado.hoy = d.hoy;
      estado.movimientos = d.movimientos;
      estado.cuadernos = d.cuadernos || {};
      estado.serie = d.serie;
      estado.acumulado = d.acumulado;
      estado.anterior = d.acumulado_anio_anterior;
      estado.cargado = true;
      if (vista.tipo === 'dia' && vista.fecha.slice(0, 7) !== estado.periodo) { vista = { tipo: 'mes', fecha: null }; }
      pintar();
    }).catch(function (err) {
      $('i-total').textContent = 'No pudimos cargar los datos';
      $('i-comparacion').textContent = err.message;
    });
  }

  function pintar() {
    var enDetalle = vista.tipo !== 'mes';
    $('i-v-mes').hidden = enDetalle;
    $('i-v-detalle').hidden = !enDetalle;
    $('i-lateral').hidden = enDetalle;
    if (enDetalle) { pintarDetalle(); } else { pintarMes(); }
  }

  function pintarMes() {
    var serie = estado.serie;
    var mes = serie[serie.length - 1];
    var previo = serie[serie.length - 2];
    var esEsteMes = estado.periodo === estado.hoy.slice(0, 7);

    $('i-mes-nombre').textContent = R.nombreMes(estado.periodo);
    $('i-mes-hoy').hidden = esEsteMes;
    if (!$('vista-ingresos').hidden) { document.title = 'Diezmos y ofrendas · ' + R.nombreMes(estado.periodo); }

    $('i-total').textContent = pesos(mes.total);
    $('i-canales').textContent = mes.total ? 'Físico ' + pesos(totalFisico()) + ' · Mercado Pago ' + pesos(sumar(digitales())) : '';
    var v = R.variacion(mes.total, previo.total);
    var comparacion;
    if (!mes.total && !previo.total) { comparacion = 'Todavía no hay nada cargado en ' + R.soloMes(estado.periodo) + '.'; }
    else if (!v) { comparacion = 'No hay datos de ' + R.soloMes(previo.periodo) + ' para comparar.'; }
    else { comparacion = mayuscula(v.frase) + ' ' + R.soloMes(previo.periodo) + ' (' + pesos(previo.total) + ').' + (esEsteMes ? ' El mes todavía no terminó.' : ''); }
    $('i-comparacion').textContent = comparacion;

    $('i-resumen').innerHTML = TIPOS.slice(0, 3).map(function (t) {
      return '<div><strong>' + pesos(mes[t.id]) + '</strong><span><i class="punto c-' + t.id + '"></i>' + t.varios + '</span></div>';
    }).join('');

    pintarDias();
    pintarLineaMp();
    pintarGrafico(serie.slice(1));
    pintarCrecimiento(mes, previo, serie[0], serie.slice(1));
    pintarTabla(serie.slice(1));
  }

  /* Una línea por día con movimientos, más los domingos pasados del mes que faltan cargar. */
  function pintarDias() {
    var porDia = {};
    fisicos().forEach(function (m) { (porDia[m.fecha] || (porDia[m.fecha] = [])).push(m); });
    Object.keys(estado.cuadernos).forEach(function (f) { porDia[f] = porDia[f] || []; });

    var p = estado.periodo.split('-');
    var diasDelMes = new Date(Date.UTC(+p[0], +p[1], 0)).getUTCDate();
    for (var d = 1; d <= diasDelMes; d++) {
      var f = estado.periodo + '-' + String(d).padStart(2, '0');
      if (f <= estado.hoy && utc(f).getUTCDay() === 0 && !porDia[f]) { porDia[f] = null; }
    }
    var fechas = Object.keys(porDia).sort().reverse();
    if (!fechas.length) {
      $('i-dias').innerHTML = '<div class="vacio"><strong>Sin reuniones cargadas</strong><span>Sacales una foto al cuaderno y a la planilla de diezmos, o cargá el día a mano.</span></div>';
      return;
    }
    $('i-dias').innerHTML = fechas.map(function (f) {
      var lista = porDia[f];
      if (lista === null) {
        return '<button type="button" class="linea falta" data-falta="' + f + '"><b>' + esc(mayuscula(fechaLarga(f))) + '</b>' +
          '<span class="pill g1">Falta cargar</span><span class="flecha" aria-hidden="true">›</span></button>';
      }
      var cuaderno = estado.cuadernos[f];
      var resto = restoDia(f, lista);
      var total = sumar(lista) + resto;
      var sobra = cuaderno && sumar(lista) - cuaderno >= 0.01;
      var aviso = '';
      if (!lista.length) { aviso = 'Total del cuaderno · falta el detalle por persona'; }
      else if (resto) { aviso = 'Falta detallar ' + pesos(resto) + ' del cuaderno'; }
      else if (sobra) { aviso = 'Lo cargado supera el total del cuaderno'; }
      return '<button type="button" class="linea" data-dia="' + f + '"><b>' + esc(mayuscula(fechaLarga(f))) + '</b>' +
        '<span class="monto">' + pesos(total) + '</span><span class="flecha" aria-hidden="true">›</span>' +
        (lista.length ? '<small>' + esc(desglose(porTipo(lista))) + '</small>' : '') +
        (aviso ? '<small><span class="pill g1">' + esc(aviso) + '</span></small>' : '') + '</button>';
    }).join('');
  }

  function pintarLineaMp() {
    var lista = digitales();
    if (!lista.length) {
      $('i-mp').innerHTML = '<div class="vacio"><strong>Mercado Pago sin cargar</strong><span>Subí el resumen de cuenta de ' + esc(R.soloMes(estado.periodo)) + ' (PDF o fotos). Podés subirlo varias veces: lo que ya estaba no se repite.</span></div>';
      return;
    }
    var s = porTipo(lista);
    $('i-mp').innerHTML = '<button type="button" class="linea mp" data-mp><b>Mercado Pago · ' + esc(R.soloMes(estado.periodo)) + '</b>' +
      '<span class="monto">' + pesos(sumar(lista)) + '</span><span class="flecha" aria-hidden="true">›</span>' +
      '<small>' + (lista.length === 1 ? '1 transferencia' : lista.length + ' transferencias') + ' · se suma al mes, no al domingo</small>' +
      (s.otro ? '<small><span class="pill g1">' + pesos(s.otro) + ' sin clasificar</span></small>' : '') + '</button>';
  }

  /* ---------- Detalle: un día o Mercado Pago del mes ---------- */
  function pintarDetalle() {
    var esDia = vista.tipo === 'dia';
    var lista = esDia ? fisicos().filter(function (m) { return m.fecha === vista.fecha; }) : digitales();
    var cuaderno = esDia ? estado.cuadernos[vista.fecha] : null;
    var detallado = sumar(lista);
    var total = esDia ? detallado + restoDia(vista.fecha, lista) : detallado;
    var s = porTipo(lista);

    $('i-volver').textContent = '‹ ' + mayuscula(R.nombreMes(estado.periodo));
    $('i-d-eyebrow').textContent = esDia ? mayuscula(fechaLarga(vista.fecha)) : 'Mercado Pago · ' + R.nombreMes(estado.periodo);
    $('i-d-total').textContent = pesos(total);
    $('i-d-sub').textContent = esDia ? 'Lo que entró en efectivo ese día.' + (cuaderno ? ' Tocá "Agregar a mano" para corregir el total del cuaderno.' : '')
      : (lista.length ? 'Cargado hasta el ' + fechaCorta(lista[lista.length - 1].fecha) + '. Tocá una transferencia para clasificarla o corregirla.' : '');
    document.title = (esDia ? mayuscula(fechaCorta(vista.fecha)) : 'Mercado Pago') + ' · Diezmos y ofrendas';

    var control = $('i-d-control');
    control.hidden = !cuaderno;
    if (cuaderno) {
      var diferencia = detallado - cuaderno;
      var coincide = Math.abs(diferencia) < 0.01;
      control.className = 'control' + (coincide ? '' : ' mal');
      if (coincide) { control.textContent = '✓ El detalle coincide con el total anotado en el cuaderno (' + pesosExactos(cuaderno) + ').'; }
      else if (!lista.length) { control.textContent = 'Este es el total anotado en el cuaderno. Falta cargar la planilla con el detalle de diezmos, ofrendas y misiones.'; }
      else if (diferencia < 0) { control.textContent = 'El cuaderno dice ' + pesosExactos(cuaderno) + ' y el detalle cargado suma ' + pesosExactos(detallado) + ': faltan detallar ' + pesosExactos(-diferencia) + '.'; }
      else { control.textContent = 'El detalle cargado suma ' + pesosExactos(detallado) + ' y supera al cuaderno (' + pesosExactos(cuaderno) + ') por ' + pesosExactos(diferencia) + '. Revisá si hay algo repetido.'; }
    }

    var orden = esDia ? TIPOS : [TIPOS[3], TIPOS[0], TIPOS[1], TIPOS[2]];
    var bloques = orden.filter(function (t) { return s[t.id]; }).map(function (t) {
      var filas = lista.filter(function (m) { return m.tipo === t.id; });
      return '<section class="bloque">' +
        '<h3><i class="punto c-' + t.id + '"></i>' + (t.id === 'mision' ? 'Ofrenda misiones' : (t.id === 'otro' ? 'Sin clasificar' : t.varios)) + ' <b>' + pesos(s[t.id]) + '</b></h3>' +
        (t.id === 'otro' && !esDia ? '<p class="muted chico">Tocá cada una y elegí si es diezmo, ofrenda o misiones.</p>' : '') +
        '<ul class="gente">' + filas.map(function (m) {
          var nombre = m.persona || (t.id === 'ofrenda' ? 'Total, sin detalle por persona' : 'Sin nombre');
          return '<li><button type="button" data-editar="' + m.id + '"><span>' + esc(nombre) +
            (esDia ? '' : '<small>' + esc(fechaCorta(m.fecha)) + '</small>') + '</span><b>' + pesosExactos(m.monto) + '</b></button></li>';
        }).join('') + '</ul></section>';
    }).join('');
    $('i-d-bloques').innerHTML = bloques || '<div class="vacio"><strong>Sin detalle cargado</strong><span>Sacale una foto a la planilla de ese día o cargalo a mano.</span></div>';

    if ($('i-d-foto')) { $('i-d-foto').textContent = esDia ? 'Agregar otra foto de este día' : 'Subir un resumen más nuevo'; }
    borrarGrupo.confirma = false;
    $('i-d-borrar').textContent = esDia ? 'Borrar este día' : 'Borrar Mercado Pago de ' + R.soloMes(estado.periodo);
    $('i-d-borrar').hidden = !lista.length && !cuaderno;
  }

  function irA(tipoVista, fecha) {
    vista = { tipo: tipoVista, fecha: fecha || null };
    pintar();
    window.scrollTo(0, 0);
  }
  $('i-volver').addEventListener('click', function () { irA('mes'); });
  $('i-dias').addEventListener('click', function (e) {
    var linea = e.target.closest('.linea');
    if (!linea) { return; }
    if (linea.dataset.dia) { irA('dia', linea.dataset.dia); }
    else if (linea.dataset.falta) { abrirDia(linea.dataset.falta, null, [filaVacia()]); }
  });
  $('i-mp').addEventListener('click', function (e) { if (e.target.closest('[data-mp]')) { irA('mp'); } });

  var borrarGrupo = { confirma: false };
  $('i-d-borrar').addEventListener('click', function () {
    var boton = this;
    if (!borrarGrupo.confirma) {
      borrarGrupo.confirma = true;
      boton.textContent = '¿Seguro? Tocá de nuevo para borrar todo';
      return;
    }
    boton.disabled = true;
    var cuerpo = vista.tipo === 'dia' ? { canal: 'fisico', fecha: vista.fecha } : { canal: 'mp', periodo: estado.periodo };
    api('borrar_grupo_ingresos', cuerpo).then(function () {
      toast(vista.tipo === 'dia' ? 'Día borrado.' : 'Mercado Pago del mes borrado.');
      vista = { tipo: 'mes', fecha: null };
      return cargar(estado.periodo);
    }).catch(function (err) { toast(err.message); }).then(function () { boton.disabled = false; });
  });

  /* ---------- Gráfico: barras apiladas de 12 meses ---------- */
  function pintarGrafico(meses) {
    var maximo = Math.max.apply(null, meses.map(function (m) { return m.total; }));
    var caja = $('i-grafico');
    if (!maximo) {
      caja.innerHTML = '<p class="grafico-vacio">Cuando cargues movimientos, acá vas a ver cómo viene cada mes.</p>';
      $('i-lectura').textContent = '';
      return;
    }
    caja.innerHTML = '<span class="grafico-tope">' + esc('$ ' + fmtCorto.format(maximo)) + '</span>' +
      '<div class="columnas">' + meses.map(function (m, i) {
        var tramos = TIPOS.map(function (t) {
          if (!m[t.id]) { return ''; }
          return '<span class="tramo c-' + t.id + '" style="height:' + (m[t.id] / maximo * 100).toFixed(2) + '%"></span>';
        }).join('');
        return '<button type="button" class="col' + (i === meses.length - 1 ? ' actual' : '') + '" data-i="' + i + '" aria-label="' + esc(lectura(m)) + '">' +
          '<span class="pila">' + tramos + '</span>' +
          '<span class="col-mes">' + R.MES_CORTO[+m.periodo.split('-')[1] - 1] + '</span>' +
          '</button>';
      }).join('') + '</div>';
    mostrarLectura(meses.length - 1);
  }
  function lectura(m) {
    if (!m.total) { return mayuscula(R.nombreMes(m.periodo)) + ': sin movimientos'; }
    return mayuscula(R.nombreMes(m.periodo)) + ': ' + pesos(m.total) + ' — ' + desglose(m).toLowerCase();
  }
  function mostrarLectura(i) {
    var m = estado.serie.slice(1)[i];
    if (!m) { return; }
    Array.prototype.forEach.call(document.querySelectorAll('#i-grafico .col'), function (c) {
      c.classList.toggle('mirando', +c.dataset.i === i);
    });
    $('i-lectura').innerHTML = '<strong>' + esc(mayuscula(R.nombreMes(m.periodo))) + ': ' + (m.total ? pesos(m.total) : 'sin movimientos') + '</strong>' +
      TIPOS.filter(function (t) { return m[t.id]; }).map(function (t) {
        return '<span><i class="punto c-' + t.id + '"></i>' + t.varios + ' ' + pesos(m[t.id]) + '</span>';
      }).join('');
  }
  ['mouseover', 'focusin', 'click'].forEach(function (evento) {
    $('i-grafico').addEventListener(evento, function (e) {
      var col = e.target.closest ? e.target.closest('.col') : null;
      if (col) { mostrarLectura(+col.dataset.i); }
    });
  });
  $('i-grafico').addEventListener('mouseleave', function () { mostrarLectura(11); });

  function pintarCrecimiento(mes, previo, anioPasado, meses) {
    var conDatos = meses.filter(function (m) { return m.total > 0; });
    var promedio = conDatos.length ? sumar(conDatos.map(function (m) { return { monto: m.total }; })) / conDatos.length : 0;
    var anio = estado.periodo.slice(0, 4);
    function fila(titulo, v, detalle) {
      return '<div><dt>' + esc(titulo) + '</dt>' +
        '<dd class="' + (v ? v.clase : 'igual') + '">' + (v ? esc(v.texto) : 'Sin datos') + '</dd>' +
        '<dd class="chico muted">' + esc(detalle) + '</dd></div>';
    }
    $('i-crecimiento').innerHTML =
      fila('Contra ' + R.soloMes(previo.periodo), R.variacion(mes.total, previo.total), previo.total ? 'Fueron ' + pesos(previo.total) : 'No hay movimientos cargados') +
      fila('Contra ' + R.nombreMes(anioPasado.periodo), R.variacion(mes.total, anioPasado.total), anioPasado.total ? 'Fueron ' + pesos(anioPasado.total) : 'No hay movimientos cargados') +
      fila('Acumulado ' + anio, R.variacion(estado.acumulado, estado.anterior),
        pesos(estado.acumulado) + (estado.anterior ? ' · ' + (+anio - 1) + ' a esta altura: ' + pesos(estado.anterior) : '')) +
      '<div><dt>Promedio por mes</dt><dd>' + (promedio ? pesos(promedio) : 'Sin datos') + '</dd>' +
        '<dd class="chico muted">' + (conDatos.length ? 'Sobre ' + conDatos.length + (conDatos.length === 1 ? ' mes' : ' meses') + ' con movimientos' : 'Últimos 12 meses') + '</dd></div>';
  }

  function pintarTabla(meses) {
    var n = function (v) { return fmtEntero.format(Math.round(v)); };
    $('i-tabla').innerHTML = '<thead><tr><th scope="col">Mes</th><th scope="col">Diezmos</th><th scope="col">Ofrendas</th><th scope="col">Misiones</th><th scope="col">Total</th></tr></thead><tbody>' +
      meses.slice().reverse().map(function (m) {
        return '<tr><th scope="row">' + esc(mesCorto(m.periodo)) + '</th><td>' + n(m.diezmo) + '</td><td>' + n(m.ofrenda) +
          '</td><td>' + n(m.mision) + '</td><td><strong>' + n(m.total) + '</strong></td></tr>';
      }).join('') + '</tbody>';
  }

  /* ---------- Navegación por mes ---------- */
  $('i-mes-ant').addEventListener('click', function () { cargar(R.moverMes(estado.periodo, -1)); });
  $('i-mes-sig').addEventListener('click', function () { cargar(R.moverMes(estado.periodo, 1)); });
  $('i-mes-hoy').addEventListener('click', function () { cargar(); });

  /* ---------- Formulario ----------
     modo.tipo: 'dia' (una reunión: fecha y cuaderno arriba, renglones sin fecha),
                'mp'  (transferencias: cada renglón con su fecha),
                'editar' (un solo movimiento ya guardado). */
  var dlg = $('i-dlg');
  var modo = { tipo: 'dia', id: null, canal: 'fisico' };
  var confirmaBorrado = false;

  function htmlFilaCuaderno(d) {
    var previo = estado.cuadernos[d.fecha];
    var cambia = previo && Math.abs(previo - d.total) >= 0.01;
    return '<fieldset class="fila">' +
      '<div class="fila-cab"><span class="fila-n">' + (cambia ? ' <span class="pill g1">Antes decía ' + esc(pesosExactos(previo)) + '</span>' : '') + '</span>' +
        '<button class="btn btn-fantasma btn-chico" type="button" data-quitar>Quitar</button></div>' +
      '<div class="fila-campos">' +
        '<label class="campo"><span>Fecha</span><input type="date" data-c="fecha" value="' + esc(d.fecha || '') + '" /></label>' +
        '<label class="campo"><span>Total del día ($)</span><input type="text" inputmode="decimal" autocomplete="off" data-c="monto" placeholder="0" value="' + (d.total ? esc(R.paraCampo(d.total)) : '') + '" /></label>' +
      '</div></fieldset>';
  }

  function htmlFila(m) {
    var opciones = TIPOS.map(function (t) {
      return '<option value="' + t.id + '"' + (t.id === (m.tipo || 'diezmo') ? ' selected' : '') + '>' + t.uno + '</option>';
    }).join('');
    return '<fieldset class="fila" data-ref="' + esc(m.referencia || '') + '">' +
      '<div class="fila-cab"><span class="fila-n">' + (m.duplicado ? ' <span class="pill g1">Posible duplicado</span>' : '') + '</span>' +
        '<button class="btn btn-fantasma btn-chico" type="button" data-quitar>Quitar</button></div>' +
      '<div class="fila-campos">' +
        '<label class="campo c-fecha"><span>Fecha</span><input type="date" data-c="fecha" value="' + esc(m.fecha || '') + '" /></label>' +
        '<label class="campo"><span>Tipo</span><select data-c="tipo">' + opciones + '</select></label>' +
        '<label class="campo"><span>Monto ($)</span><input type="text" inputmode="decimal" autocomplete="off" data-c="monto" placeholder="0" value="' + (m.monto ? esc(R.paraCampo(m.monto)) : '') + '" /></label>' +
        '<label class="campo ancho"><span>Persona <em>(vacío si es un total)</em></span><input type="text" data-c="persona" maxlength="80" autocapitalize="words" value="' + esc(m.persona || '') + '" /></label>' +
      '</div></fieldset>';
  }
  function filaVacia(fecha) { return { fecha: fecha || '', tipo: 'diezmo', monto: 0, persona: '' }; }

  function actualizarPie() {
    var filas = dlg.querySelectorAll('.fila');
    var suma = 0;
    Array.prototype.forEach.call(filas, function (f) { suma += R.leerMonto(f.querySelector('[data-c="monto"]').value) || 0; });
    dlg.classList.toggle('una', modo.tipo === 'editar');
    $('i-guardar').textContent = modo.tipo === 'cuaderno' ? (filas.length === 1 ? 'Guardar 1 día' : 'Guardar ' + filas.length + ' días')
      : (modo.tipo !== 'editar' && filas.length ? 'Guardar · ' + pesos(suma) : 'Guardar');
    $('i-otra').hidden = modo.tipo === 'editar' || modo.tipo === 'cuaderno' || filas.length >= MAX_FILAS;

    var pie = $('i-suma');
    var cuaderno = modo.tipo === 'dia' ? R.leerMonto($('i-cuaderno').value) : null;
    pie.hidden = !(cuaderno && filas.length);
    if (cuaderno && filas.length) {
      var diferencia = suma - cuaderno;
      var coincide = Math.abs(diferencia) < 0.01;
      pie.className = 'control' + (coincide ? '' : ' mal');
      pie.textContent = coincide ? '✓ La suma coincide con el cuaderno.'
        : 'La suma da ' + pesosExactos(suma) + ' y el cuaderno dice ' + pesosExactos(cuaderno) + ': ' + (diferencia > 0 ? 'sobran ' : 'faltan ') + pesosExactos(Math.abs(diferencia)) + '.';
    }
  }

  function abrir(nuevoModo, titulo, filas, nota) {
    modo = nuevoModo;
    confirmaBorrado = false;
    dlg.className = 'modo-' + modo.tipo;
    $('i-dlg-titulo').textContent = titulo;
    $('i-nota').textContent = nota || '';
    $('i-nota').hidden = !nota;
    $('i-error').hidden = true;
    $('i-cab-dia').hidden = modo.tipo !== 'dia';
    $('i-borrar').hidden = modo.tipo !== 'editar';
    $('i-borrar').textContent = 'Eliminar';
    $('i-filas').innerHTML = filas.map(modo.tipo === 'cuaderno' ? htmlFilaCuaderno : htmlFila).join('');
    actualizarPie();
    if (dlg.showModal) { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    dlg.scrollTop = 0;
  }
  function abrirDia(fecha, cuaderno, filas, nota, titulo) {
    $('i-fecha').value = fecha || '';
    $('i-cuaderno').value = cuaderno ? R.paraCampo(cuaderno) : '';
    abrir({ tipo: 'dia', id: null, canal: 'fisico' }, titulo || 'Cargar un día', filas, nota);
  }
  function cerrar() { if (dlg.close) { dlg.close(); } else { dlg.removeAttribute('open'); } }
  function error(texto) { $('i-error').textContent = texto; $('i-error').hidden = false; }

  $('i-agregar').addEventListener('click', function () {
    abrirDia(estado.periodo === estado.hoy.slice(0, 7) ? estado.hoy : '', null, [filaVacia()]);
  });
  $('i-d-agregar').addEventListener('click', function () {
    if (vista.tipo === 'dia') {
      abrirDia(vista.fecha, estado.cuadernos[vista.fecha], [filaVacia()], '', 'Agregar a ' + fechaCorta(vista.fecha));
    } else {
      abrir({ tipo: 'mp', id: null, canal: 'mp' }, 'Agregar transferencia', [filaVacia(estado.periodo === estado.hoy.slice(0, 7) ? estado.hoy : '')]);
    }
  });
  $('i-cancelar').addEventListener('click', cerrar);
  $('i-otra').addEventListener('click', function () {
    $('i-filas').insertAdjacentHTML('beforeend', htmlFila(filaVacia()));
    actualizarPie();
    var nueva = $('i-filas').lastElementChild;
    nueva.scrollIntoView({ block: 'nearest' });
    nueva.querySelector('[data-c="monto"]').focus();
  });
  $('i-filas').addEventListener('click', function (e) {
    var quitar = e.target.closest('[data-quitar]');
    if (!quitar) { return; }
    quitar.closest('.fila').remove();
    actualizarPie();
  });
  dlg.addEventListener('input', function (e) {
    if (e.target.dataset.c === 'monto' || e.target.id === 'i-cuaderno') { actualizarPie(); }
  });

  $('i-d-bloques').addEventListener('click', function (e) {
    var boton = e.target.closest('[data-editar]');
    if (!boton) { return; }
    var m = estado.movimientos.filter(function (x) { return x.id === +boton.dataset.editar; })[0];
    if (m) { abrir({ tipo: 'editar', id: m.id, canal: m.canal }, m.canal === 'mp' ? 'Editar transferencia' : 'Editar movimiento', [m]); }
  });

  function leerFilas() {
    var filas = dlg.querySelectorAll('.fila');
    var conFecha = modo.tipo !== 'dia';
    var salida = [];
    for (var i = 0; i < filas.length; i++) {
      var campo = function (c) { return filas[i].querySelector('[data-c="' + c + '"]'); };
      var cual = filas.length > 1 ? ' del renglón ' + (i + 1) : '';
      if (conFecha && !campo('fecha').value) { campo('fecha').focus(); return 'Elegí la fecha' + cual + '.'; }
      var monto = R.leerMonto(campo('monto').value);
      if (monto === null) { campo('monto').focus(); return 'Escribí el monto' + cual + ' (solo números, por ejemplo 150.000).'; }
      var fila = { tipo: campo('tipo').value, monto: monto, persona: campo('persona').value.trim(), referencia: filas[i].dataset.ref || '' };
      if (conFecha) { fila.fecha = campo('fecha').value; }
      salida.push(fila);
    }
    return salida;
  }

  $('i-form').addEventListener('submit', function (e) {
    e.preventDefault();
    $('i-error').hidden = true;
    if (modo.tipo === 'cuaderno') { guardarCuaderno(); return; }
    var filas = leerFilas();
    if (typeof filas === 'string') { error(filas); return; }

    var pedido, destino, aviso;
    if (modo.tipo === 'editar') {
      var m = filas[0];
      m.id = modo.id;
      destino = m.fecha.slice(0, 7);
      aviso = 'Cambios guardados.';
      pedido = api('editar_ingreso', m);
    } else if (modo.tipo === 'dia') {
      var fecha = $('i-fecha').value;
      if (!fecha) { error('Elegí la fecha de la reunión.'); $('i-fecha').focus(); return; }
      var textoCuaderno = $('i-cuaderno').value.trim();
      var cuaderno = R.leerMonto(textoCuaderno);
      if (textoCuaderno && cuaderno === null) { error('Escribí el total del cuaderno solo con números, o dejalo vacío.'); $('i-cuaderno').focus(); return; }
      if (!filas.length && cuaderno === null) { error('No quedó ningún renglón para guardar.'); return; }
      destino = fecha.slice(0, 7);
      aviso = 'Día guardado.';
      vista = { tipo: 'dia', fecha: fecha };
      pedido = api('guardar_ingresos', { canal: 'fisico', fecha: fecha, total_cuaderno: cuaderno, movimientos: filas });
    } else {
      if (!filas.length) { error('No quedó ninguna transferencia para guardar.'); return; }
      destino = filas[filas.length - 1].fecha.slice(0, 7);
      aviso = filas.length === 1 ? 'Transferencia guardada.' : 'Se guardaron ' + filas.length + ' transferencias.';
      vista = { tipo: 'mp', fecha: null };
      pedido = api('guardar_ingresos', { canal: 'mp', movimientos: filas });
    }
    var boton = $('i-guardar');
    boton.disabled = true;
    pedido.then(function () {
      cerrar();
      toast(aviso);
      return cargar(destino);
    }).then(function () {
      if (modo.tipo === 'dia' && totalesPendientes.length) {
        var resto = totalesPendientes;
        totalesPendientes = [];
        abrirCuaderno(resto, 'En las fotos también había totales de otros días del cuaderno. Revisalos y guardalos.');
      }
    }).catch(function (err) {
      error(err.message);
    }).then(function () { boton.disabled = false; });
  });

  /* Totales del libro: un renglón por reunión. */
  var totalesPendientes = [];
  function abrirCuaderno(totales, nota) {
    abrir({ tipo: 'cuaderno', id: null, canal: 'fisico' }, 'Totales del cuaderno', totales, nota);
  }
  function guardarCuaderno() {
    var filas = dlg.querySelectorAll('.fila');
    var dias = [];
    for (var i = 0; i < filas.length; i++) {
      var fecha = filas[i].querySelector('[data-c="fecha"]');
      var monto = filas[i].querySelector('[data-c="monto"]');
      if (!fecha.value) { fecha.focus(); error('Elegí la fecha del renglón ' + (i + 1) + '.'); return; }
      var total = R.leerMonto(monto.value);
      if (total === null) { monto.focus(); error('Escribí el total del renglón ' + (i + 1) + ' (solo números, por ejemplo 1.368.300).'); return; }
      dias.push({ fecha: fecha.value, total: total });
    }
    if (!dias.length) { error('No quedó ningún renglón para guardar.'); return; }
    var boton = $('i-guardar');
    boton.disabled = true;
    api('guardar_cuaderno', { dias: dias }).then(function () {
      cerrar();
      toast(dias.length === 1 ? 'Total guardado.' : 'Se guardaron los totales de ' + dias.length + ' días.');
      vista = { tipo: 'mes', fecha: null };
      return cargar(dias[dias.length - 1].fecha.slice(0, 7));
    }).catch(function (err) { error(err.message); }).then(function () { boton.disabled = false; });
  }

  $('i-borrar').addEventListener('click', function () {
    var boton = this;
    if (!confirmaBorrado) {
      confirmaBorrado = true;
      boton.textContent = '¿Seguro? Tocá de nuevo';
      return;
    }
    boton.disabled = true;
    api('borrar_ingreso', { id: modo.id }).then(function () {
      cerrar();
      toast('Movimiento eliminado.');
      return cargar(estado.periodo);
    }).catch(function (err) {
      error(err.message);
    }).then(function () { boton.disabled = false; });
  });

  /* ---------- Cargar con fotos o PDF ---------- */
  var entrada = $('i-archivo');
  if (entrada) {
    var destinoLectura = 'dia';
    var elegir = function (destino) { destinoLectura = destino; entrada.click(); };
    $('i-foto-dia').addEventListener('click', function () { elegir('dia'); });
    $('i-foto-mp').addEventListener('click', function () { elegir('mp'); });
    $('i-d-foto').addEventListener('click', function () { elegir(vista.tipo === 'mp' ? 'mp' : 'dia'); });

    var botones = [$('i-foto-dia'), $('i-foto-mp'), $('i-d-foto')];
    var ocupado = function (texto) {
      botones.forEach(function (b) { b.disabled = !!texto; });
      $('i-leyendo').textContent = texto || '';
      $('i-leyendo').hidden = !texto;
      if (texto) { toast(texto); }
    };

    var mostrarDia = function (l) {
      totalesPendientes = [];
      if (!l.es_valido) {
        toast(l.notas || 'No encontré diezmos ni ofrendas en esas fotos. Probá de nuevo, con buena luz y sin recortar.');
        return;
      }
      var totales = l.totales || [];
      if (!l.movimientos.length) {
        abrirCuaderno(totales, 'Leí ' + (totales.length === 1 ? '1 renglón' : totales.length + ' renglones') + ' del cuaderno. Revisá fechas y totales antes de guardar: la letra manuscrita puede confundir alguna cifra.' +
          ' Después podés abrir cada día y sumarle la planilla con el detalle.' + (l.notas ? ' ' + l.notas : ''));
        return;
      }
      var fecha = l.fecha || (vista.tipo === 'dia' ? vista.fecha : '');
      var delDia = totales.filter(function (t) { return t.fecha === fecha; })[0];
      l.total_cuaderno = delDia ? delDia.total : null;
      totalesPendientes = totales.filter(function (t) { return t.fecha !== fecha; });
      var nota = 'Leí ' + (l.movimientos.length === 1 ? '1 renglón' : l.movimientos.length + ' renglones') + '. Revisá nombres y montos antes de guardar.';
      if (!fecha) { nota += ' No encontré la fecha: elegila arriba.'; }
      if (l.movimientos.some(function (m) { return m.duplicado; })) { nota += ' Hay renglones que parecen ya cargados: si son los mismos, quitalos.'; }
      if (l.notas) { nota += ' ' + l.notas; }
      abrirDia(fecha, l.total_cuaderno || estado.cuadernos[fecha], l.movimientos, nota, 'Revisá lo que leí');
    };
    var mostrarMp = function (l) {
      var salteadas = l.omitidos ? (l.omitidos === 1 ? ' Salteé 1 que ya estaba cargada.' : ' Salteé ' + l.omitidos + ' que ya estaban cargadas.') : '';
      if (!l.es_valido) {
        toast(l.notas || 'Ese archivo no parece un resumen de cuenta. Probá con el PDF que descargás de Mercado Pago.');
        return;
      }
      if (!l.movimientos.length) {
        toast('No hay transferencias nuevas en ese resumen.' + salteadas);
        return;
      }
      var nota = 'Encontré ' + (l.movimientos.length === 1 ? '1 transferencia nueva' : l.movimientos.length + ' transferencias nuevas') + '.' + salteadas +
        ' Revisalas y elegí el tipo de las que sepas; las demás quedan sin clasificar para después.';
      if (l.notas) { nota += ' ' + l.notas; }
      abrir({ tipo: 'mp', id: null, canal: 'mp' }, 'Revisá lo que leí', l.movimientos, nota);
    };

    entrada.addEventListener('change', function () {
      var archivos = Array.prototype.slice.call(entrada.files);
      entrada.value = '';
      if (!archivos.length) { return; }
      if (archivos.length > MAX_ARCHIVOS) { toast('Elegí hasta ' + MAX_ARCHIVOS + ' fotos o archivos por vez.'); return; }
      var esMp = destinoLectura === 'mp';
      ocupado(esMp ? 'Leyendo el resumen… puede tardar un par de minutos. No cierres la pantalla.' : 'Leyendo las fotos… puede tardar hasta un minuto.');
      Promise.all(archivos.map(R.prepararArchivo)).then(function (listos) {
        return api(esMp ? 'leer_mp' : 'leer_dia', { archivos: listos });
      }).then(function (d) {
        ocupado('');
        $('toast').hidden = true;
        (esMp ? mostrarMp : mostrarDia)(d.lectura);
      }).catch(function (err) {
        ocupado('');
        toast(err.message);
      });
    });
  }

  /* ---------- Se carga la primera vez que se abre la pestaña ---------- */
  R.alMostrar.ingresos = function () {
    if (estado.cargado) { pintar(); return; }
    cargar();
  };
})();
