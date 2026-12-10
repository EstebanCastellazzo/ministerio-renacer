<?php
/**
 * Casilla de facturas: lee los emails nuevos, saca los datos con Claude y los carga.
 *   - Si la factura es de un servicio que ya está en el panel (mismo número de referencia),
 *     actualiza sola el vencimiento y el monto de ese mes.
 *   - Si no lo reconoce, la deja "para revisar" en el panel: nunca crea un servicio sola,
 *     porque a una casilla de email le puede llegar cualquier cosa.
 * Configuración en config.php: 'facturas_correo' => ['host' => ..., 'usuario' => ..., 'clave' => ...].
 */
declare(strict_types=1);

const CORREO_MAX_POR_VEZ = 5;
const CORREO_MAX_ADJUNTO = 5242880; // 5 MB

function correo_config(?array $config): ?array
{
    $c = $config['facturas_correo'] ?? null;
    if (!is_array($c) || empty($c['host']) || empty($c['usuario']) || empty($c['clave'])) {
        return null;
    }
    return $c;
}

function correo_texto(string $t, ?string $charset = null): string
{
    if ($charset && strcasecmp($charset, 'utf-8') !== 0 && strcasecmp($charset, 'default') !== 0) {
        $convertido = @mb_convert_encoding($t, 'UTF-8', $charset);
        if (is_string($convertido)) {
            $t = $convertido;
        }
    }
    return mb_check_encoding($t, 'UTF-8') ? $t : mb_convert_encoding($t, 'UTF-8', 'ISO-8859-1');
}

function correo_cabecera(?string $valor): string
{
    $salida = '';
    foreach (imap_mime_header_decode((string)$valor) as $parte) {
        $salida .= correo_texto($parte->text, $parte->charset);
    }
    return trim($salida);
}

function correo_decodificar(string $dato, int $codificacion): string
{
    if ($codificacion === ENCBASE64) {
        return (string)base64_decode($dato);
    }
    return $codificacion === ENCQUOTEDPRINTABLE ? quoted_printable_decode($dato) : $dato;
}

/** Recorre las partes del email y junta el texto y los adjuntos que sirven (PDF o imagen). */
function correo_partes($imap, int $numero, object $estructura, string $prefijo, array &$salida): void
{
    if (!empty($estructura->parts)) {
        foreach ($estructura->parts as $i => $parte) {
            correo_partes($imap, $numero, $parte, $prefijo === '' ? (string)($i + 1) : $prefijo . '.' . ($i + 1), $salida);
        }
        return;
    }
    $seccion = $prefijo === '' ? '1' : $prefijo;
    $subtipo = strtolower((string)($estructura->subtype ?? ''));
    $params  = [];
    foreach ([$estructura->parameters ?? null, $estructura->dparameters ?? null] as $grupo) {
        foreach (is_array($grupo) ? $grupo : [] as $p) { // cuando no hay parámetros llega un objeto vacío
            $params[strtolower($p->attribute)] = $p->value;
        }
    }
    $mime = null;
    if ((int)$estructura->type === TYPEAPPLICATION && $subtipo === 'pdf') {
        $mime = 'application/pdf';
    } elseif ((int)$estructura->type === TYPEAPPLICATION && $subtipo === 'octet-stream'
        && preg_match('/\.pdf$/i', (string)($params['filename'] ?? $params['name'] ?? ''))) {
        $mime = 'application/pdf';
    } elseif ((int)$estructura->type === TYPEIMAGE && in_array($subtipo, ['jpeg', 'png', 'webp'], true)) {
        $mime = 'image/' . $subtipo;
    }

    if ($mime !== null) {
        if (count($salida['adjuntos']) >= 2 || (int)($estructura->bytes ?? 0) > CORREO_MAX_ADJUNTO * 1.4) {
            return;
        }
        $binario = correo_decodificar((string)imap_fetchbody($imap, $numero, $seccion, FT_PEEK), (int)$estructura->encoding);
        // Las imágenes chicas suelen ser logos de la firma: no sirven y cuestan lectura.
        if ($binario === '' || strlen($binario) > CORREO_MAX_ADJUNTO || ($mime !== 'application/pdf' && strlen($binario) < 30000)) {
            return;
        }
        if ((new finfo(FILEINFO_MIME_TYPE))->buffer($binario) !== $mime) {
            return;
        }
        $salida['adjuntos'][] = ['base64' => base64_encode($binario), 'tipo' => $mime];
        return;
    }
    if ((int)$estructura->type === TYPETEXT && in_array($subtipo, ['plain', 'html'], true)) {
        $texto = correo_texto(
            correo_decodificar((string)imap_fetchbody($imap, $numero, $seccion, FT_PEEK), (int)$estructura->encoding),
            $params['charset'] ?? null
        );
        if ($subtipo === 'html') {
            $texto = html_entity_decode(strip_tags(preg_replace('~<(style|script)\b.*?</\1>~is', ' ', $texto) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $texto = trim((string)preg_replace('/[ \t\r]*\n\s*/u', "\n", (string)preg_replace('/[ \t\x{00A0}]+/u', ' ', $texto)));
        if ($texto !== '' && ($subtipo === 'plain' || $salida['texto'] === '')) {
            $salida['texto'] = $texto;
        }
    }
}

function correo_solo_letras_y_numeros(?string $t): string
{
    return (string)preg_replace('/[^a-z0-9]/', '', strtolower((string)$t));
}

/** Busca el servicio activo al que corresponde la factura: solo por número de referencia. */
function correo_buscar_servicio(PDO $pdo, array $factura): ?int
{
    $ref = correo_solo_letras_y_numeros($factura['referencia']);
    if (strlen($ref) < 4) {
        return null;
    }
    foreach ($pdo->query('SELECT id, referencia FROM servicios WHERE activo = 1 AND referencia IS NOT NULL') as $s) {
        if (correo_solo_letras_y_numeros($s['referencia']) === $ref) {
            return (int)$s['id'];
        }
    }
    return null;
}

/**
 * Revisa la casilla. Devuelve ['ok' => bool, 'mensaje' => texto para mostrar, 'aplicadas' => n, 'pendientes' => n].
 */
function correo_revisar(PDO $pdo, array $config): array
{
    $c = correo_config($config);
    if ($c === null) {
        return ['ok' => false, 'mensaje' => 'Falta configurar la casilla de facturas ("facturas_correo" en config.php).'];
    }
    if (empty($config['anthropic_key'])) {
        return ['ok' => false, 'mensaje' => 'Falta la API key de Claude ("anthropic_key" en config.php).'];
    }
    if (!function_exists('imap_open')) {
        return ['ok' => false, 'mensaje' => 'El hosting no tiene activada la extensión "imap" de PHP. Se activa en cPanel → Select PHP Version → Extensions.'];
    }
    srv_preparar($pdo);

    $puerto = (int)($c['puerto'] ?? 993);
    $buzon  = sprintf('{%s:%d/imap%s}INBOX', $c['host'], $puerto, (string)($c['opciones'] ?? '/ssl'));
    $imap   = @imap_open($buzon, (string)$c['usuario'], (string)$c['clave'], 0, 1);
    if (!$imap) {
        error_log('Panel finanzas - casilla de facturas: ' . (imap_last_error() ?: 'sin detalle'));
        imap_errors();
        return ['ok' => false, 'mensaje' => 'No pudimos entrar a la casilla de facturas. Revisá servidor, usuario y contraseña en config.php.'];
    }

    imap_errors(); // descarta avisos del saludo del servidor
    $nuevos    = imap_search($imap, 'UNSEEN') ?: [];
    $quedan    = max(0, count($nuevos) - CORREO_MAX_POR_VEZ);
    $aplicadas = $pendientes = $otras = 0;
    $yaVisto   = $pdo->prepare('SELECT 1 FROM facturas_recibidas WHERE mensaje_id = ?');
    $alta      = $pdo->prepare(
        'INSERT INTO facturas_recibidas (mensaje_id, recibido_en, remitente, asunto, servicio, empresa, referencia, vencimiento, monto, estado, servicio_id, nota)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach (array_slice($nuevos, 0, CORREO_MAX_POR_VEZ) as $numero) {
        $cab       = imap_headerinfo($imap, $numero);
        $mensajeId = mb_substr(trim((string)($cab->message_id ?? '')) ?: 'sin-id-' . sha1(($cab->date ?? '') . ($cab->subject ?? '')), 0, 190);
        $yaVisto->execute([$mensajeId]);
        if ($yaVisto->fetchColumn()) {
            imap_setflag_full($imap, (string)$numero, '\\Seen');
            continue;
        }
        $de     = isset($cab->from[0]) ? ($cab->from[0]->mailbox ?? '') . '@' . ($cab->from[0]->host ?? '') : '';
        $asunto = correo_cabecera($cab->subject ?? '');
        $fecha  = date('Y-m-d H:i:s', (int)($cab->udate ?? time()));

        $partes = ['texto' => '', 'adjuntos' => []];
        correo_partes($imap, $numero, imap_fetchstructure($imap, $numero), '', $partes);
        $texto = "De: $de\nAsunto: $asunto\n\n" . mb_substr($partes['texto'], 0, 6000);

        try {
            $f = leer_factura_con_claude($config, $partes['adjuntos'], $texto);
        } catch (ClaudeError $e) {
            // Queda sin leer para reintentar en la próxima pasada.
            imap_errors();
    imap_alerts();
    imap_close($imap);
            return ['ok' => false, 'mensaje' => $e->getMessage(), 'aplicadas' => $aplicadas, 'pendientes' => $pendientes];
        }

        $estado     = 'sin_factura';
        $servicioId = null;
        $nota       = $f['notas'];
        if ($f['es_factura']) {
            $estado     = 'pendiente';
            $servicioId = correo_buscar_servicio($pdo, $f);
            $periodo    = $f['vencimiento'] !== '' ? periodo_valido(substr($f['vencimiento'], 0, 7)) : null;
            if ($servicioId !== null && $periodo !== null) {
                $pdo->prepare(
                    'INSERT INTO pagos (servicio_id, periodo, vencimiento, monto) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE vencimiento = VALUES(vencimiento), monto = COALESCE(VALUES(monto), monto)'
                )->execute([$servicioId, $periodo, $f['vencimiento'], $f['monto']]);
                $estado = 'aplicada';
                $aplicadas++;
            } else {
                $pendientes++;
            }
        } else {
            $otras++;
        }
        $periodoArchivo = ($estado === 'aplicada') ? $periodo : null;
        $alta->execute([
            $mensajeId, $fecha, mb_substr($de, 0, 190), mb_substr($asunto, 0, 190),
            $f['servicio'] ?: null, $f['empresa'] ?: null, $f['referencia'] ?: null,
            $f['vencimiento'] ?: null, $f['monto'], $estado, $servicioId, $nota ?: null,
        ]);
        // Se guarda el adjunto para poder ver la factura y su QR desde el panel.
        if ($partes['adjuntos'] && $estado !== 'sin_factura') {
            $recibidaId = (int)$pdo->lastInsertId();
            $adjunto    = $partes['adjuntos'][0];
            if ($estado === 'aplicada') {
                srv_guardar_archivo($pdo, $adjunto['base64'], $adjunto['tipo'], null, $servicioId, $periodoArchivo);
            } else {
                srv_guardar_archivo($pdo, $adjunto['base64'], $adjunto['tipo'], $recibidaId);
            }
        }
        imap_setflag_full($imap, (string)$numero, '\\Seen');
    }
    imap_errors();
    imap_alerts();
    imap_close($imap);

    $partesMensaje = [];
    if ($aplicadas) { $partesMensaje[] = $aplicadas === 1 ? '1 factura cargada' : "$aplicadas facturas cargadas"; }
    if ($pendientes) { $partesMensaje[] = $pendientes === 1 ? '1 para revisar' : "$pendientes para revisar"; }
    if ($otras) { $partesMensaje[] = $otras === 1 ? '1 email que no era factura' : "$otras emails que no eran factura"; }
    if ($quedan) { $partesMensaje[] = "quedan $quedan emails para la próxima revisión"; }

    return [
        'ok'         => true,
        'mensaje'    => $partesMensaje ? ucfirst(implode(', ', $partesMensaje)) . '.' : 'No había emails nuevos en la casilla.',
        'aplicadas'  => $aplicadas,
        'pendientes' => $pendientes,
    ];
}
