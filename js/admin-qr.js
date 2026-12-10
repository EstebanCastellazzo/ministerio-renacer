/* Ministerio Cristiano Renacer — QR de las facturas.
   Busca el código QR dentro de la factura guardada (foto o PDF) y lo vuelve a dibujar nítido.
   Todo pasa en el navegador: las librerías de js/vendor se cargan recién cuando hacen falta. */
(function () {
  'use strict';

  var VENDOR = '../js/vendor/';
  var MAX_CODIGOS = 3;
  var cargados = {};

  function cargar(archivo) {
    if (!cargados[archivo]) {
      cargados[archivo] = new Promise(function (ok, mal) {
        var s = document.createElement('script');
        s.src = VENDOR + archivo;
        s.onload = ok;
        s.onerror = function () { delete cargados[archivo]; mal(new Error('No se pudo cargar ' + archivo)); };
        document.head.appendChild(s);
      });
    }
    return cargados[archivo];
  }

  function lienzo(ancho, alto) {
    var c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(ancho));
    c.height = Math.max(1, Math.round(alto));
    return c;
  }

  /* Lee todos los QR de un sector del lienzo. Cada uno que encuentra lo tapa de blanco y vuelve a buscar. */
  function leerSector(c, x, y, ancho, alto, hallados) {
    var ctx = c.getContext('2d', { willReadFrequently: true });
    for (var i = 0; i < MAX_CODIGOS && hallados.length < MAX_CODIGOS; i++) {
      var img = ctx.getImageData(x, y, ancho, alto);
      var r = window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
      if (!r) { return; }
      if (r.data && hallados.indexOf(r.data) === -1) { hallados.push(r.data); }
      var p = r.location;
      ctx.fillStyle = '#fff';
      ctx.beginPath();
      ctx.moveTo(x + p.topLeftCorner.x, y + p.topLeftCorner.y);
      ctx.lineTo(x + p.topRightCorner.x, y + p.topRightCorner.y);
      ctx.lineTo(x + p.bottomRightCorner.x, y + p.bottomRightCorner.y);
      ctx.lineTo(x + p.bottomLeftCorner.x, y + p.bottomLeftCorner.y);
      ctx.closePath();
      ctx.fill();
      ctx.lineWidth = 12; ctx.strokeStyle = '#fff'; ctx.stroke();
    }
  }

  /* Primero la hoja entera; si no aparece nada, por sectores (un QR chico en una hoja grande). */
  function leerLienzo(c, hallados) {
    leerSector(c, 0, 0, c.width, c.height, hallados);
    if (hallados.length || Math.max(c.width, c.height) < 900) { return; }
    var a = Math.ceil(c.width / 2), h = Math.ceil(c.height / 2);
    for (var fy = 0; fy < 3; fy++) {
      for (var fx = 0; fx < 3; fx++) {
        leerSector(c, Math.floor(fx * (c.width - a) / 2), Math.floor(fy * (c.height - h) / 2), a, h, hallados);
        if (hallados.length >= MAX_CODIGOS) { return; }
      }
    }
  }

  function deImagen(blob, hallados) {
    return new Promise(function (ok, mal) {
      var url = URL.createObjectURL(blob);
      var img = new Image();
      img.onload = function () {
        var escala = Math.min(1, 2400 / Math.max(img.naturalWidth, img.naturalHeight));
        var c = lienzo(img.naturalWidth * escala, img.naturalHeight * escala);
        var ctx = c.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        leerLienzo(c, hallados);
        ok();
      };
      img.onerror = function () { URL.revokeObjectURL(url); mal(new Error('No se pudo abrir la imagen.')); };
      img.src = url;
    });
  }

  function dePdf(blob, hallados) {
    return cargar('pdf.min.js').then(function () {
      return blob.arrayBuffer();
    }).then(function (datos) {
      var pdfjs = window.pdfjsLib;
      pdfjs.GlobalWorkerOptions.workerSrc = VENDOR + 'pdf.worker.min.js';
      return pdfjs.getDocument({ data: datos, isEvalSupported: false }).promise;
    }).then(function (pdf) {
      var paginas = Math.min(pdf.numPages, 3);
      var paso = function (n) {
        if (n > paginas || hallados.length >= MAX_CODIGOS) { return pdf.destroy(); }
        return pdf.getPage(n).then(function (pagina) {
          var base = pagina.getViewport({ scale: 1 });
          var vista = pagina.getViewport({ scale: Math.min(3, 2200 / Math.max(base.width, base.height)) });
          var c = lienzo(vista.width, vista.height);
          var ctx = c.getContext('2d', { willReadFrequently: true });
          ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
          return pagina.render({ canvasContext: ctx, viewport: vista }).promise.then(function () {
            leerLienzo(c, hallados);
            return paso(n + 1);
          });
        });
      };
      return paso(1);
    });
  }

  /* Devuelve la lista de textos de los QR que trae la factura guardada (vacía si no trae). */
  function buscar(archivoId) {
    var hallados = [];
    return Promise.all([
      cargar('jsQR.js'),
      fetch('api.php?accion=factura_archivo&id=' + encodeURIComponent(archivoId), { credentials: 'same-origin' })
        .then(function (r) {
          if (!r.ok) { throw new Error('No se pudo abrir la factura.'); }
          return r.blob();
        })
    ]).then(function (v) {
      var blob = v[1];
      return blob.type === 'application/pdf' ? dePdf(blob, hallados) : deImagen(blob, hallados);
    }).then(function () {
      return hallados.filter(function (t) { return t.length <= 2000; });
    });
  }

  function esc(t) {
    return String(t).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /* Qué clase de QR es, para no confundir el fiscal con uno de pago. */
  function clasificar(texto) {
    if (/^000201/.test(texto)) {
      return { titulo: 'QR para pagar', ayuda: 'Escanealo con Mercado Pago o la app del banco desde otro celular.' };
    }
    if (/^https?:\/\/[^\s]*(afip|arca)\.gob\.ar/i.test(texto)) {
      return { titulo: 'QR fiscal (ARCA)', ayuda: 'Sirve para comprobar que la factura es real. No es para pagar.', enlace: true };
    }
    if (/^https?:\/\/\S+$/i.test(texto)) {
      return { titulo: 'QR de la factura', ayuda: 'Lleva a una página de la empresa. Mirá bien la dirección antes de abrirla.', enlace: true };
    }
    return { titulo: 'QR de la factura', ayuda: '' };
  }

  function dibujar(texto) {
    if (!window.qrcode) { return ''; }
    try {
      window.qrcode.stringToBytes = window.qrcode.stringToBytesFuncs['UTF-8'];
      var qr = window.qrcode(0, 'M');
      qr.addData(texto, 'Byte');
      qr.make();
      return qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
    } catch (e) {
      return '';
    }
  }

  /* HTML de un QR: el dibujo, qué es y botones para copiar o abrir. Requiere preparar() antes. */
  function html(texto) {
    var c = clasificar(texto);
    var corto = texto.length > 90 ? texto.slice(0, 90) + '…' : texto;
    return '<div class="qr">' +
      '<div class="qr-dibujo" role="img" aria-label="' + esc(c.titulo) + '">' + dibujar(texto) + '</div>' +
      '<div class="qr-datos"><strong>' + esc(c.titulo) + '</strong>' +
      (c.ayuda ? '<span>' + esc(c.ayuda) + '</span>' : '') +
      '<code>' + esc(corto) + '</code>' +
      '<div class="qr-botones">' +
      '<button type="button" class="btn btn-fantasma btn-chico" data-qr-copiar="' + esc(texto) + '">Copiar código</button>' +
      (c.enlace ? '<a class="btn btn-fantasma btn-chico" target="_blank" rel="noopener noreferrer" href="' + esc(texto) + '">Abrir enlace</a>' : '') +
      '</div></div></div>';
  }

  document.addEventListener('click', function (e) {
    var boton = e.target.closest && e.target.closest('[data-qr-copiar]');
    if (!boton) { return; }
    var listo = function (ok) {
      boton.textContent = ok ? 'Copiado' : 'No se pudo copiar';
      setTimeout(function () { boton.textContent = 'Copiar código'; }, 1800);
    };
    (navigator.clipboard ? navigator.clipboard.writeText(boton.dataset.qrCopiar) : Promise.reject())
      .then(function () { listo(true); }, function () { listo(false); });
  });

  window.RenacerQR = {
    buscar: function (id) { return cargar('qrcode.js').then(function () { return buscar(id); }); },
    preparar: function () { return cargar('qrcode.js'); },
    html: html
  };
})();
