/* =========================================
   Panel de administración — Diezmos y ofrendas
   Resumen por mes, gráfico de 12 meses, crecimiento y carga con foto.
   Usa las utilidades que comparte js/admin.js (window.RenacerAdmin).
   ========================================= */
(function () {
  'use strict';

  var R = window.RenacerAdmin;
  if (!R || !document.getElementById('vista-ingresos')) { return; }
  var $ = R.$, api = R.api, esc = R.esc, toast = R.toast;

  var TIPOS = [
    { id: 'diezmo', uno: 'Diezmo', varios: 'Diezmos' },
    { id: 'ofrenda', uno: 'Ofrenda', varios: 'Ofrendas' },
    { id: 'otro', uno: 'Otro', varios: 'Otros' }
  ];
  var MEDIOS = [
    { id: 'efectivo', nombre: 'Efectivo' },
    { id: 'transferencia', nombre: 'Transferencia' },
    { id: 'otro', nombre: 'Otro' }
  ];
  var MAX_FILAS = 60;

  var estado = { periodo: null, hoy: null, movimientos: [], serie: [], acumulado: 0, anterior: 0, cargado: false };

  /* ---------- Plata y fechas ---------- */
  var fmtEntero = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 });
  var fmtExacto = new Intl.NumberFormat('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  var fmtCorto = new Intl.NumberFormat('es-AR', { notation: 'compact', maximumFractionDigits: 1 });

  function pesos(n) { return '$ ' + fmtEntero.format(Math.round(n)); }
  function pesosExactos(n) { return '$ ' + (Math.round(n * 100) % 100 === 0 ? fmtEntero.format(n) : fmtExacto.format(n)); }
  function paraCampo(n) { return Math.round(n * 100) % 100 === 0 ? fmtEntero.format(n) : fmtExacto.format(n); }

  /* "1.234,50", "$ 1.234", "1234.5" o "1234,5" → número. Devuelve null si no se entiende. */
  function leerMonto(texto) {
    var t = String(texto || '').replace(/[$\s]/g, '');
    if (!t) { return null; }
    if (t.indexOf(',') !== -1) { t = t.replace(/\./g, '').replace(',', '.'); }
    else if (/^\d{1,3}(\.\d{3})+$/.test(t)) { t = t.replace(/\./g, ''); }
    if (!/^\d+(\.\d{1,2})?$/.test(t)) { return null; }
    var n = parseFloat(t);
    return n > 0 ? n : null;
  }

  function fechaCorta(fecha) {
    var p = fecha.split('-');
    return (+p[2]) + ' ' + R.MES_CORTO[+p[1] - 1];
  }
  function mesCorto(periodo) {
    var p = periodo.split('-');
    return R.MES_CORTO[+p[1] - 1] + ' ' + p[0].slice(2);
  }
  function mayuscula(t) { return t.charAt(0).toUpperCase() + t.slice(1); }
  function nombreTipo(id) { return TIPOS.filter(function (t) { return t.id === id; })[0].uno; }
  function nombreMedio(id) { return MEDIOS.filter(function (m) { return m.id === id; })[0].nombre; }

  /* ---------- Traer y pintar ---------- */
  function cargar(periodo) {
    return api('ingresos', null, periodo ? '&periodo=' + periodo : '').then(function (d) {
      estado.periodo = d.periodo;
      estado.hoy = d.hoy;
      estado.movimientos = d.movimientos;
      estado.serie = d.serie;
      estado.acumulado = d.acumulado;
      estado.anterior = d.acumulado_anio_anterior;
      estado.cargado = true;
      pintar();
    }).catch(function (err) {
      $('i-total').textContent = 'No pudimos cargar los datos';
      $('i-comparacion').textContent = err.message;
    });
  }

  /* Texto de variación: nunca depende solo del color (lleva signo y palabra). */
  function variacion(actual, previo) {
    if (!previo) { return null; }
    var pct = (actual - previo) / previo * 100;
    var redondo = Math.abs(pct) >= 10 ? Math.round(pct) : Math.round(pct * 10) / 10;
    var texto = String(Math.abs(redondo)).replace('.', ',') + ' %';
    if (redondo === 0) { return { clase: 'igual', texto: 'Igual', frase: 'igual que' }; }
    return redondo > 0
      ? { clase: 'sube', texto: '▲ ' + texto, frase: texto + ' más que' }
      : { clase: 'baja', texto: '▼ ' + texto, frase: texto + ' menos que' };
  }

  function pintar() {
    var serie = estado.serie;
    var mes = serie[serie.length - 1];
    var previo = serie[serie.length - 2];
    var anioPasado = serie[0];
    var esEsteMes = estado.periodo === estado.hoy.slice(0, 7);

    $('i-mes-nombre').textContent = R.nombreMes(estado.periodo);
    $('i-mes-hoy').hidden = esEsteMes;
    if (!$('vista-ingresos').hidden) { document.title = 'Diezmos y ofrendas · ' + R.nombreMes(estado.periodo); }

    $('i-total').textContent = pesos(mes.total);
    var v = variacion(mes.total, previo.total);
    var comparacion;
    if (!mes.total && !previo.total) { comparacion = 'Todavía no hay movimientos cargados en ' + R.soloMes(estado.periodo) + '.'; }
    else if (!v) { comparacion = 'No hay datos de ' + R.soloMes(previo.periodo) + ' para comparar.'; }
    else { comparacion = mayuscula(v.frase) + ' ' + R.soloMes(previo.periodo) + ' (' + pesos(previo.total) + ').' + (esEsteMes ? ' El mes todavía no terminó.' : ''); }
    $('i-comparacion').textContent = comparacion;

    $('i-resumen').innerHTML = TIPOS.map(function (t) {
      return '<div><strong>' + pesos(mes[t.id]) + '</strong><span><i class="punto c-' + t.id + '"></i>' + t.varios + '</span></div>';
    }).join('');

    pintarGrafico(serie.slice(1));
    pintarLista();
    pintarCrecimiento(mes, previo, anioPasado, serie.slice(1));
    pintarTabla(serie.slice(1));
  }

  /* Barras apiladas de 12 meses. Cada columna es un botón: al pasar o tocar muestra los montos. */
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
    return mayuscula(R.nombreMes(m.periodo)) + ': ' + pesos(m.total) + ' — ' + TIPOS.filter(function (t) { return m[t.id]; }).map(function (t) {
      return t.varios.toLowerCase() + ' ' + pesos(m[t.id]);
    }).join(', ');
  }

  function mostrarLectura(i) {
    var meses = estado.serie.slice(1);
    var m = meses[i];
    if (!m) { return; }
    Array.prototype.forEach.call(document.querySelectorAll('#i-grafico .col'), function (c) {
      c.classList.toggle('mirando', +c.dataset.i === i);
    });
    $('i-lectura').innerHTML = '<strong>' + esc(mayuscula(R.nombreMes(m.periodo))) + ': ' + (m.total ? pesos(m.total) : 'sin movimientos') + '</strong>' +
      (m.total ? '<span>' + TIPOS.filter(function (t) { return m[t.id]; }).map(function (t) {
        return '<i class="punto c-' + t.id + '"></i>' + t.varios + ' ' + pesos(m[t.id]);
      }).join('</span><span>') + '</span>' : '');
  }

  ['mouseover', 'focusin', 'click'].forEach(function (evento) {
    $('i-grafico').addEventListener(evento, function (e) {
      var col = e.target.closest ? e.target.closest('.col') : null;
      if (col) { mostrarLectura(+col.dataset.i); }
    });
  });
  $('i-grafico').addEventListener('mouseleave', function () { mostrarLectura(11); });

  function pintarLista() {
    var lista = estado.movimientos;
    $('i-lista-titulo').textContent = lista.length ? 'Movimientos de ' + R.soloMes(estado.periodo) + ' (' + lista.length + ')' : '';
    if (!lista.length) {
      $('i-lista').innerHTML = '<div class="vacio"><strong>Sin movimientos en ' + esc(R.soloMes(estado.periodo)) + '</strong>' +
        '<span>Sacale una foto a la planilla de conteo o al comprobante, o cargalo a mano.</span></div>';
      return;
    }
    $('i-lista').innerHTML = lista.map(function (m) {
      return '<article class="mov">' +
        '<span class="mov-fecha">' + esc(fechaCorta(m.fecha)) + '</span>' +
        '<div class="mov-cuerpo">' +
          '<strong><i class="punto c-' + m.tipo + '"></i>' + nombreTipo(m.tipo) + '</strong>' +
          '<span>' + nombreMedio(m.medio) + (m.detalle ? ' · ' + esc(m.detalle) : '') + '</span>' +
        '</div>' +
        '<span class="mov-monto">' + pesosExactos(m.monto) + '</span>' +
        '<button class="btn-icono" type="button" data-editar="' + m.id + '" aria-label="Editar ' + esc(nombreTipo(m.tipo).toLowerCase() + ' del ' + fechaCorta(m.fecha)) + '">' +
          '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/></svg>' +
        '</button>' +
        '</article>';
    }).join('');
  }

  function pintarCrecimiento(mes, previo, anioPasado, meses) {
    var conDatos = meses.filter(function (m) { return m.total > 0; });
    var promedio = conDatos.length ? conDatos.reduce(function (a, m) { return a + m.total; }, 0) / conDatos.length : 0;
    var anio = estado.periodo.slice(0, 4);

    function fila(titulo, v, detalle) {
      return '<div><dt>' + esc(titulo) + '</dt>' +
        '<dd class="' + (v ? v.clase : 'igual') + '">' + (v ? esc(v.texto) : 'Sin datos') + '</dd>' +
        '<dd class="chico muted">' + esc(detalle) + '</dd></div>';
    }
    $('i-crecimiento').innerHTML =
      fila('Contra ' + R.soloMes(previo.periodo), variacion(mes.total, previo.total), previo.total ? 'Fueron ' + pesos(previo.total) : 'No hay movimientos cargados') +
      fila('Contra ' + R.nombreMes(anioPasado.periodo), variacion(mes.total, anioPasado.total), anioPasado.total ? 'Fueron ' + pesos(anioPasado.total) : 'No hay movimientos cargados') +
      fila('Acumulado ' + anio, variacion(estado.acumulado, estado.anterior),
        pesos(estado.acumulado) + (estado.anterior ? ' · ' + (+anio - 1) + ' a esta altura: ' + pesos(estado.anterior) : '')) +
      '<div><dt>Promedio por mes</dt><dd>' + (promedio ? pesos(promedio) : 'Sin datos') + '</dd>' +
        '<dd class="chico muted">' + (conDatos.length ? 'Sobre ' + conDatos.length + (conDatos.length === 1 ? ' mes' : ' meses') + ' con movimientos' : 'Últimos 12 meses') + '</dd></div>';
  }

  function pintarTabla(meses) {
    $('i-tabla').innerHTML = '<thead><tr><th scope="col">Mes</th><th scope="col">Diezmos</th><th scope="col">Ofrendas</th><th scope="col">Otros</th><th scope="col">Total</th></tr></thead><tbody>' +
      meses.slice().reverse().map(function (m) {
        return '<tr><th scope="row">' + esc(mesCorto(m.periodo)) + '</th><td>' + fmtEntero.format(Math.round(m.diezmo)) + '</td><td>' + fmtEntero.format(Math.round(m.ofrenda)) +
          '</td><td>' + fmtEntero.format(Math.round(m.otro)) + '</td><td><strong>' + fmtEntero.format(Math.round(m.total)) + '</strong></td></tr>';
      }).join('') + '</tbody>';
  }

  /* ---------- Navegación por mes ---------- */
  $('i-mes-ant').addEventListener('click', function () { cargar(R.moverMes(estado.periodo, -1)); });
  $('i-mes-sig').addEventListener('click', function () { cargar(R.moverMes(estado.periodo, 1)); });
  $('i-mes-hoy').addEventListener('click', function () { cargar(); });

  /* ---------- Formulario: agregar a mano, editar y revisar lo leído de una foto ---------- */
  var dlg = $('i-dlg');
  var modo = { tipo: 'nuevo', id: null };

  function opciones(lista, elegido, clave) {
    return lista.map(function (o) {
      return '<option value="' + o.id + '"' + (o.id === elegido ? ' selected' : '') + '>' + (o[clave]) + '</option>';
    }).join('');
  }

  function htmlFila(m) {
    return '<fieldset class="fila">' +
      '<div class="fila-cab">' +
        '<span class="fila-n">' + (m.duplicado ? ' <span class="pill g1">Posible duplicado</span>' : '') + '</span>' +
        '<button class="btn btn-fantasma btn-chico" type="button" data-quitar>Quitar</button>' +
      '</div>' +
      '<div class="fila-campos">' +
        '<label class="campo"><span>Fecha</span><input type="date" data-c="fecha" value="' + esc(m.fecha || '') + '" required /></label>' +
        '<label class="campo"><span>Monto ($)</span><input type="text" inputmode="decimal" autocomplete="off" data-c="monto" placeholder="0" value="' + (m.monto ? esc(paraCampo(m.monto)) : '') + '" required /></label>' +
        '<label class="campo"><span>Tipo</span><select data-c="tipo">' + opciones(TIPOS, m.tipo || 'diezmo', 'uno') + '</select></label>' +
        '<label class="campo"><span>Medio</span><select data-c="medio">' + opciones(MEDIOS, m.medio || 'efectivo', 'nombre') + '</select></label>' +
        '<label class="campo ancho"><span>Detalle <em>(opcional)</em></span><input type="text" data-c="detalle" maxlength="120" placeholder="Ej.: Reunión del domingo" value="' + esc(m.detalle || '') + '" /></label>' +
      '</div>' +
      '</fieldset>';
  }

  function filaVacia() {
    var enEsteMes = estado.hoy && estado.periodo === estado.hoy.slice(0, 7);
    return { fecha: enEsteMes ? estado.hoy : '', tipo: 'diezmo', medio: 'efectivo', monto: 0, detalle: '' };
  }

  function actualizarPie() {
    var filas = dlg.querySelectorAll('.fila');
    var suma = 0;
    Array.prototype.forEach.call(filas, function (f) { suma += leerMonto(f.querySelector('[data-c="monto"]').value) || 0; });
    var varias = modo.tipo !== 'editar' && filas.length > 1;
    dlg.classList.toggle('una', filas.length <= 1 && !dlg.querySelector('.fila .pill'));
    $('i-guardar').textContent = varias ? 'Guardar ' + filas.length + ' · ' + pesos(suma) : 'Guardar';
    $('i-otra').hidden = modo.tipo === 'editar' || filas.length >= MAX_FILAS;
  }

  function abrir(tipo, filas, nota, id) {
    modo = { tipo: tipo, id: id || null };
    $('i-dlg-titulo').textContent = tipo === 'editar' ? 'Editar movimiento' : (tipo === 'foto' ? 'Revisá lo que leí' : 'Agregar movimiento');
    $('i-nota').textContent = nota || '';
    $('i-nota').hidden = !nota;
    $('i-error').hidden = true;
    $('i-borrar').hidden = tipo !== 'editar';
    $('i-filas').innerHTML = filas.map(htmlFila).join('');
    actualizarPie();
    if (dlg.showModal) { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    dlg.scrollTop = 0;
  }
  function cerrar() { if (dlg.close) { dlg.close(); } else { dlg.removeAttribute('open'); } }
  function error(texto) { $('i-error').textContent = texto; $('i-error').hidden = false; }

  $('i-agregar').addEventListener('click', function () { abrir('nuevo', [filaVacia()]); });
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
  $('i-filas').addEventListener('input', function (e) {
    if (e.target.dataset.c === 'monto') { actualizarPie(); }
  });

  $('i-lista').addEventListener('click', function (e) {
    var boton = e.target.closest('[data-editar]');
    if (!boton) { return; }
    var m = estado.movimientos.filter(function (x) { return x.id === +boton.dataset.editar; })[0];
    if (m) { abrir('editar', [m], '', m.id); }
  });

  function leerFilas() {
    var filas = dlg.querySelectorAll('.fila');
    var salida = [];
    for (var i = 0; i < filas.length; i++) {
      var campo = function (c) { return filas[i].querySelector('[data-c="' + c + '"]'); };
      var cual = filas.length > 1 ? ' del movimiento ' + (i + 1) : '';
      if (!campo('fecha').value) { campo('fecha').focus(); return 'Elegí la fecha' + cual + '.'; }
      var monto = leerMonto(campo('monto').value);
      if (monto === null) { campo('monto').focus(); return 'Escribí el monto' + cual + ' (solo números, por ejemplo 150.000).'; }
      salida.push({
        fecha: campo('fecha').value, tipo: campo('tipo').value, medio: campo('medio').value,
        monto: monto, detalle: campo('detalle').value.trim()
      });
    }
    return salida.length ? salida : 'No quedó ningún movimiento para guardar.';
  }

  $('i-form').addEventListener('submit', function (e) {
    e.preventDefault();
    $('i-error').hidden = true;
    var filas = leerFilas();
    if (typeof filas === 'string') { error(filas); return; }
    var boton = $('i-guardar');
    boton.disabled = true;
    var pedido;
    if (modo.tipo === 'editar') {
      var m = filas[0];
      m.id = modo.id;
      pedido = api('editar_ingreso', m);
    } else {
      pedido = api('guardar_ingresos', { movimientos: filas });
    }
    pedido.then(function () {
      cerrar();
      var destino = filas[0].fecha.slice(0, 7);
      toast(modo.tipo === 'editar' ? 'Movimiento actualizado.' : (filas.length === 1 ? 'Movimiento guardado.' : 'Se guardaron ' + filas.length + ' movimientos.'));
      return cargar(destino);
    }).catch(function (err) {
      error(err.message);
    }).then(function () { boton.disabled = false; });
  });

  $('i-borrar').addEventListener('click', function () {
    if (!window.confirm('¿Eliminar este movimiento? No se puede deshacer.')) { return; }
    var boton = this;
    boton.disabled = true;
    api('borrar_ingreso', { id: modo.id }).then(function () {
      cerrar();
      toast('Movimiento eliminado.');
      return cargar(estado.periodo);
    }).catch(function (err) {
      error(err.message);
    }).then(function () { boton.disabled = false; });
  });

  /* ---------- Cargar con una foto ---------- */
  var botonFoto = $('i-foto');
  if (botonFoto) {
    var entrada = $('i-archivo');
    botonFoto.addEventListener('click', function () { entrada.click(); });
    entrada.addEventListener('change', function () {
      var archivo = entrada.files[0];
      entrada.value = '';
      if (!archivo) { return; }
      var texto = $('i-foto-texto');
      var original = texto.textContent;
      botonFoto.disabled = true;
      texto.textContent = 'Leyendo la foto…';
      R.prepararArchivo(archivo).then(function (datos) {
        return api('leer_ingresos', datos);
      }).then(function (d) {
        var l = d.lectura;
        if (!l.es_valido) {
          toast(l.notas || 'No encontré diezmos ni ofrendas en ese archivo. Probá con otra foto, con buena luz y sin recortar.');
          return;
        }
        var nota = 'Leí ' + (l.movimientos.length === 1 ? '1 movimiento' : l.movimientos.length + ' movimientos') + '. Revisalos antes de guardar.';
        if (l.movimientos.some(function (m) { return !m.fecha; })) { nota += ' Falta elegir alguna fecha.'; }
        if (l.movimientos.some(function (m) { return m.duplicado; })) { nota += ' Hay alguno que parece ya cargado: si es el mismo, quitalo.'; }
        if (l.notas) { nota += ' ' + l.notas; }
        abrir('foto', l.movimientos, nota);
      }).catch(function (err) {
        toast(err.message);
      }).then(function () {
        botonFoto.disabled = false;
        texto.textContent = original;
      });
    });
  }

  /* ---------- Se carga la primera vez que se abre la pestaña ---------- */
  R.alMostrar.ingresos = function () {
    if (estado.cargado) { document.title = 'Diezmos y ofrendas · ' + R.nombreMes(estado.periodo); return; }
    cargar();
  };
})();
