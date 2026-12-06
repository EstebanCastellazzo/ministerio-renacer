<?php
/**
 * Lectura de fotos, PDF o texto con Claude. La API key vive en config.php ('anthropic_key').
 * Lo usan admin/api.php (panel) y admin/cron.php (facturas que llegan por email).
 */
declare(strict_types=1);

/** Error con un mensaje que se le puede mostrar a la persona y el código HTTP que corresponde. */
class ClaudeError extends RuntimeException
{
}

/**
 * Envía a Claude los archivos (cada uno ['base64' => ..., 'tipo' => mime]) junto con las
 * instrucciones y devuelve el JSON que respeta $esquema.
 */
function claude_extraer(array $config, array $archivos, string $instrucciones, array $esquema, int $maxTokens = 4000, int $espera = 75): array
{
    $contenido = [];
    foreach ($archivos as $a) {
        $contenido[] = [
            'type'   => $a['tipo'] === 'application/pdf' ? 'document' : 'image',
            'source' => ['type' => 'base64', 'media_type' => $a['tipo'], 'data' => $a['base64']],
        ];
    }
    $contenido[] = ['type' => 'text', 'text' => $instrucciones];

    $cuerpo = [
        'model'         => 'claude-opus-5-5',
        'max_tokens'    => $maxTokens,
        'fallbacks'     => 'default',
        'output_config' => [
            'effort' => 'low',
            'format' => ['type' => 'json_schema', 'schema' => $esquema],
        ],
        'messages' => [['role' => 'user', 'content' => $contenido]],
    ];

    $base = rtrim((string)($config['anthropic_base_url'] ?? 'https://api.anthropic.com'), '/');
    $ch   = curl_init($base . '/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $espera,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $config['anthropic_key'],
            'anthropic-version: 2026-10-21',
            'anthropic-beta: server-side-fallback-2026-07-01',
        ],
        CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    $respuesta = curl_exec($ch);
    $estado    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $fallo     = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false) {
        error_log('Panel finanzas - Claude sin conexión: ' . $fallo);
        throw new ClaudeError('No pudimos conectar con Claude, o tardó demasiado. Probá de nuevo en un minuto.', 503);
    }
    $datos = json_decode((string)$respuesta, true);

    if ($estado !== 200 || !is_array($datos)) {
        $tipoError = is_array($datos) ? (string)($datos['error']['type'] ?? '') : '';
        $detalle   = is_array($datos) ? (string)($datos['error']['message'] ?? '') : '';
        error_log("Panel finanzas - Claude respondió $estado $tipoError: $detalle");
        if ($estado === 401 || $estado === 403) {
            throw new ClaudeError('La API key de Claude no es válida o no tiene permiso. Revisá "anthropic_key" en config.php.', 502);
        }
        if ($estado === 429 || $estado === 529) {
            throw new ClaudeError('Claude está con mucha demanda. Esperá un minuto y probá de nuevo.', 503);
        }
        if ($estado === 400 && stripos($detalle, 'credit') !== false) {
            throw new ClaudeError('La cuenta de Claude se quedó sin crédito. Cargá saldo en platform.claude.com (Billing).', 502);
        }
        if ($estado === 413) {
            throw new ClaudeError('El archivo es demasiado pesado. Probá con una foto más chica.', 413);
        }
        throw new ClaudeError('Claude no pudo leer el archivo. Probá de nuevo o cargá los datos a mano.', 502);
    }

    $corte = (string)($datos['stop_reason'] ?? '');
    if ($corte === 'max_tokens') {
        throw new ClaudeError('El archivo trae demasiados movimientos para leerlo de una vez. Subilo en partes (por ejemplo, de a pocas páginas).', 422);
    }
    if ($corte !== 'end_turn') {
        error_log('Panel finanzas - Claude cortó con stop_reason=' . $corte);
        throw new ClaudeError('Claude no pudo leer el archivo. Probá con otra foto o cargá los datos a mano.', 502);
    }

    $texto = '';
    foreach ($datos['content'] ?? [] as $bloque) {
        if (($bloque['type'] ?? '') === 'text') {
            $texto .= $bloque['text'];
        }
    }
    $f = json_decode($texto, true);
    if (!is_array($f)) {
        error_log('Panel finanzas - respuesta de Claude sin JSON válido');
        throw new ClaudeError('Claude no pudo leer el archivo. Probá con otra foto o cargá los datos a mano.', 502);
    }
    return $f;
}
