<?php
/**
 * API del panel de Finanzas. Responde siempre JSON.
 *   GET  api.php?accion=mes&periodo=AAAA-MM | ingresos&periodo=AAAA-MM
 *   POST api.php?accion=login | logout | marcar | guardar_servicio | borrar_servicio | leer_factura
 *        | guardar_ingresos | editar_ingreso | borrar_ingreso | leer_ingresos
 * Todo salvo "login" exige sesión de administrador; los POST exigen además el token CSRF.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/ingresos.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function responder(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function fallar(string $mensaje, int $codigo = 400): void
{
    responder(['ok' => false, 'error' => $mensaje], $codigo);
}

/** Valida un período AAAA-MM dentro de un rango razonable. */
function periodo_valido($p): ?string
{
    if (!is_string($p) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
        return null;
    }
    $max = date('Y-m', strtotime('first day of +12 months'));
    return ($p >= '2024-01' && $p <= $max) ? $p : null;
}

/** Fecha de vencimiento de un día dado dentro de un período (ajusta meses cortos). */
function fecha_en_periodo(string $periodo, int $dia): string
{
    $diasDelMes = (int)date('t', strtotime($periodo . '-01'));
    return sprintf('%s-%02d', $periodo, max(1, min($dia, $diasDelMes)));
}

/** Crea las filas del mes para los servicios activos que todavía no la tengan. */
function generar_mes(PDO $pdo, string $periodo): void
{
    $servicios = $pdo->prepare(
        "SELECT id, dia_vencimiento FROM servicios
         WHERE activo = 1 AND DATE_FORMAT(creado_en, '%Y-%m') <= ?"
    );
    $servicios->execute([$periodo]);
    $alta = $pdo->prepare('INSERT IGNORE INTO pagos (servicio_id, periodo, vencimiento) VALUES (?, ?, ?)');
    foreach ($servicios as $s) {
        $alta->execute([$s['id'], $periodo, fecha_en_periodo($periodo, (int)$s['dia_vencimiento'])]);
    }
}

/**
 * Envía una foto o PDF a Claude con las instrucciones dadas y devuelve el JSON
 * que respeta $esquema. La API key vive en config.php ('anthropic_key').
 */
function claude_extraer(array $config, string $base64, string $tipo, string $instrucciones, array $esquema): array
{
    $archivo = $tipo === 'application/pdf'
        ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => $tipo, 'data' => $base64]]
        : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $tipo, 'data' => $base64]];

    $cuerpo = [
        'model'         => 'claude-opus-5-5',
        'max_tokens'    => 4000,
        'fallbacks'     => 'default',
        'output_config' => [
            'effort' => 'low',
            'format' => ['type' => 'json_schema', 'schema' => $esquema],
        ],
        'messages' => [[
            'role'    => 'user',
            'content' => [$archivo, ['type' => 'text', 'text' => $instrucciones]],
        ]],
    ];

    $base = rtrim((string)($config['anthropic_base_url'] ?? 'https://api.anthropic.com'), '/');
    $ch   = curl_init($base . '/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 75,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $config['anthropic_key'],
            'anthropic-version: 2026-10-21',
            'anthropic-beta: server-side-fallback-2026-07-01',
        ],
        CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
    ]);
    $respuesta = curl_exec($ch);
    $estado    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $fallo     = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false) {
        error_log('Panel finanzas - Claude sin conexión: ' . $fallo);
        fallar('No pudimos conectar con Claude. Probá de nuevo en un minuto.', 502);
    }
    $datos = json_decode((string)$respuesta, true);

    if ($estado !== 200 || !is_array($datos)) {
        $tipoError = is_array($datos) ? (string)($datos['error']['type'] ?? '') : '';
        $detalle   = is_array($datos) ? (string)($datos['error']['message'] ?? '') : '';
        error_log("Panel finanzas - Claude respondió $estado $tipoError: $detalle");
        if ($estado === 401 || $estado === 403) {
            fallar('La API key de Claude no es válida o no tiene permiso. Revisá "anthropic_key" en config.php.', 502);
        }
        if ($estado === 429 || $estado === 529) {
            fallar('Claude está con mucha demanda. Esperá un minuto y probá de nuevo.', 503);
        }
        if ($estado === 400 && stripos($detalle, 'credit') !== false) {
            fallar('La cuenta de Claude se quedó sin crédito. Cargá saldo en platform.claude.com (Billing).', 502);
        }
        if ($estado === 413) {
            fallar('El archivo es demasiado pesado. Probá con una foto más chica.', 413);
        }
        fallar('Claude no pudo leer el archivo. Probá de nuevo o cargá los datos a mano.', 502);
    }

    if (($datos['stop_reason'] ?? '') !== 'end_turn') {
        error_log('Panel finanzas - Claude cortó con stop_reason=' . ($datos['stop_reason'] ?? '?'));
        fallar('Claude no pudo leer el archivo. Probá con otra foto o cargá los datos a mano.', 502);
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
        fallar('Claude no pudo leer el archivo. Probá con otra foto o cargá los datos a mano.', 502);
    }
    return $f;
}

/**
 * Lee una factura (foto o PDF) con Claude y devuelve los datos para precargar el formulario.
 * La API key vive en config.php ('anthropic_key'); el archivo no se guarda en el servidor.
 */
function leer_factura_con_claude(array $config, string $base64, string $tipo): array
{
    $esquema = [
        'type'       => 'object',
        'properties' => [
            'es_factura'  => ['type' => 'boolean', 'description' => 'true si el archivo es una factura o boleta de un servicio y se puede leer.'],
            'servicio'    => ['type' => 'string', 'description' => 'Nombre corto del servicio: Luz, Gas, Agua, Internet, Teléfono, ABL, Seguro, Alarma, etc.'],
            'empresa'     => ['type' => 'string', 'description' => 'Empresa u organismo que emite la factura. Vacío si no figura.'],
            'referencia'  => ['type' => 'string', 'description' => 'Número que se usa para pagar o identificar la cuenta, tal como figura impreso. Vacío si no figura.'],
            'vencimiento' => ['type' => 'string', 'description' => 'Fecha del primer vencimiento en formato AAAA-MM-DD. Vacío si no figura o no se lee con seguridad.'],
            'notas'       => ['type' => 'string', 'description' => 'Una frase breve en español rioplatense para quien carga el dato: qué número se tomó como referencia y cualquier dato dudoso o ilegible. Vacío si no hay nada que aclarar.'],
        ],
        'required'             => ['es_factura', 'servicio', 'empresa', 'referencia', 'vencimiento', 'notas'],
        'additionalProperties' => false,
    ];

    $instrucciones = "Sos el asistente del panel de finanzas de una iglesia en Argentina. "
        . "Te paso la factura de un servicio (foto o PDF) y necesito los datos para registrar el pago. Hoy es " . date('Y-m-d') . ".\n\n"
        . "Cómo elegir cada dato:\n"
        . "- Referencia: si la factura trae un código de pago electrónico (Pago Mis Cuentas, Link Pagos, Banelco), usá ese, porque es el que se tipea para pagar. "
        . "Si no, usá el número de cliente, cuenta, contrato, suministro, NIS o partida. No uses el número de factura ni el CUIT. Copialo tal cual está impreso.\n"
        . "- Vencimiento: si hay primer y segundo vencimiento, usá el primero. Las fechas argentinas vienen como día/mes/año.\n"
        . "- Si un dato no figura o no se llega a leer, dejalo vacío y avisá en las notas. Es preferible un campo vacío a un número adivinado, "
        . "porque una persona va a revisar el formulario antes de guardar.\n"
        . "- Si el archivo no es una factura de un servicio, o está tan borroso que no se puede leer, respondé es_factura en false.";

    $f = claude_extraer($config, $base64, $tipo, $instrucciones, $esquema);

    $limpio = static function ($v, int $max): string {
        return mb_substr(trim(is_string($v) ? $v : ''), 0, $max);
    };
    $vence = $limpio($f['vencimiento'] ?? '', 10);
    $fecha = DateTime::createFromFormat('!Y-m-d', $vence);
    if (!$fecha || $fecha->format('Y-m-d') !== $vence) {
        $vence = '';
    }

    return [
        'es_factura'  => !empty($f['es_factura']),
        'servicio'    => $limpio($f['servicio'] ?? '', 80),
        'empresa'     => $limpio($f['empresa'] ?? '', 80),
        'referencia'  => $limpio($f['referencia'] ?? '', 60),
        'vencimiento' => $vence,
        'notas'       => $limpio($f['notas'] ?? '', 300),
    ];
}

/**
 * Valida el archivo subido para leer con Claude y descuenta una lectura del tope diario.
 * Devuelve [config, base64, tipo].
 */
function preparar_lectura(array $entrada): array
{
    $config = fin_config();
    if (empty($config['anthropic_key'])) {
        fallar('La lectura con foto no está activada (falta "anthropic_key" en config.php).', 501);
    }
    // Tope diario por sesión: evita gastar crédito por un error o un abuso.
    $hoy = date('Y-m-d');
    if (($_SESSION['lecturas_dia'] ?? '') !== $hoy) {
        $_SESSION['lecturas_dia'] = $hoy;
        $_SESSION['lecturas']     = 0;
    }
    if ($_SESSION['lecturas'] >= FIN_MAX_LECTURAS_DIA) {
        fallar('Llegaste al máximo de ' . FIN_MAX_LECTURAS_DIA . ' lecturas con foto por día. Lo demás cargalo a mano.', 429);
    }

    $tipo   = (string)($entrada['tipo'] ?? '');
    $base64 = (string)($entrada['archivo'] ?? '');
    if (!in_array($tipo, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
        fallar('Subí una foto (JPG, PNG o WebP) o un PDF.', 415);
    }
    $binario = base64_decode($base64, true);
    if ($binario === false || $binario === '') {
        fallar('No pudimos leer el archivo. Probá de nuevo.');
    }
    if (strlen($binario) > 5 * 1024 * 1024) {
        fallar('El archivo pesa más de 5 MB. Probá con una foto más chica.', 413);
    }
    $real = (new finfo(FILEINFO_MIME_TYPE))->buffer($binario);
    if ($real !== $tipo) {
        fallar('El archivo no parece ser una foto o un PDF válido.', 415);
    }
    unset($binario);

    $_SESSION['lecturas']++;
    session_write_close(); // la llamada tarda unos segundos: no bloquear otras pestañas
    set_time_limit(100);
    return [$config, $base64, $tipo];
}

if (fin_config() === null) {
    fallar((string)fin_config_error(), 500);
}

$accion  = (string)($_GET['accion'] ?? '');
$metodo  = $_SERVER['REQUEST_METHOD'];
$entrada = [];
if ($metodo === 'POST') {
    $entrada = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($entrada)) {
        fallar('Datos inválidos.');
    }
}

try {
    $pdo = fin_pdo();

    // ---------- Ingreso ----------
    if ($accion === 'login') {
        if ($metodo !== 'POST') {
            fallar('Método no permitido.', 405);
        }
        fin_sesion();
        $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);

        $pdo->exec('DELETE FROM login_intentos WHERE creado_en < NOW() - INTERVAL 1 DAY');
        $cuenta = $pdo->prepare(
            'SELECT COUNT(*) FROM login_intentos WHERE ip = ? AND creado_en > NOW() - INTERVAL ' . FIN_VENTANA_MIN . ' MINUTE'
        );
        $cuenta->execute([$ip]);
        if ((int)$cuenta->fetchColumn() >= FIN_MAX_INTENTOS) {
            fallar('Demasiados intentos. Esperá ' . FIN_VENTANA_MIN . ' minutos y probá de nuevo.', 429);
        }

        $email = mb_strtolower(trim((string)($entrada['email'] ?? '')));
        $clave = (string)($entrada['password'] ?? '');

        $busca = $pdo->prepare('SELECT id, email, password_hash, nombre, rol FROM usuarios WHERE email = ?');
        $busca->execute([$email]);
        $u = $busca->fetch();

        // Se verifica siempre contra algún hash para no revelar por tiempo si el email existe.
        $hash = $u['password_hash'] ?? '$2y$10$MBTcN0g/Lnn6JNDT3JH.iON9oz6CNINYC7Zej3SaHQwUseYUIq9N6';
        $coincide = password_verify($clave, $hash);

        if (!$u || !$coincide || $u['rol'] !== 'admin') {
            $pdo->prepare('INSERT INTO login_intentos (ip) VALUES (?)')->execute([$ip]);
            fallar('Email o contraseña incorrectos.', 401);
        }

        session_regenerate_id(true);
        $_SESSION['usuario'] = ['id' => (int)$u['id'], 'email' => $u['email'], 'nombre' => $u['nombre'], 'rol' => $u['rol']];
        $_SESSION['csrf']    = bin2hex(random_bytes(32));
        if (!empty($entrada['recordar'])) {
            fin_recordar_crear($pdo, (int)$u['id']);
        }
        responder(['ok' => true]);
    }

    // ---------- De acá en adelante: solo administradores ----------
    $admin = fin_admin();
    if ($admin === null) {
        fallar('Tu sesión se cerró. Volvé a ingresar.', 401);
    }
    if ($metodo === 'POST' && !hash_equals(fin_csrf(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        fallar('La página quedó desactualizada. Recargala e intentá de nuevo.', 403);
    }

    switch ($accion) {
        case 'logout':
            fin_recordar_olvidar();
            $_SESSION = [];
            session_destroy();
            responder(['ok' => true]);

        case 'mes':
            $periodo = periodo_valido($_GET['periodo'] ?? date('Y-m'));
            if ($periodo === null) {
                fallar('Mes inválido.');
            }
            generar_mes($pdo, $periodo);

            $lista = $pdo->prepare(
                'SELECT s.id, s.nombre, s.detalle, s.referencia, p.vencimiento, p.pagado_en,
                        (SELECT MAX(p2.pagado_en) FROM pagos p2
                          WHERE p2.servicio_id = s.id AND p2.periodo <= p.periodo) AS ultimo_pago
                 FROM pagos p
                 JOIN servicios s ON s.id = p.servicio_id
                 WHERE p.periodo = ?
                 ORDER BY p.vencimiento, s.nombre'
            );
            $lista->execute([$periodo]);

            // Primer pago del mes anterior: base del recordatorio "ya pasó un mes".
            $anterior = date('Y-m', strtotime($periodo . '-01 -1 month'));
            $primer   = $pdo->prepare('SELECT MIN(pagado_en) FROM pagos WHERE periodo = ?');
            $primer->execute([$anterior]);

            responder([
                'ok'                   => true,
                'periodo'              => $periodo,
                'hoy'                  => date('Y-m-d'),
                'servicios'            => array_map(static function (array $f): array {
                    $f['id'] = (int)$f['id'];
                    return $f;
                }, $lista->fetchAll()),
                'primer_pago_anterior' => $primer->fetchColumn() ?: null,
            ]);

        case 'marcar':
            $periodo = periodo_valido($entrada['periodo'] ?? null);
            $id      = filter_var($entrada['servicio_id'] ?? null, FILTER_VALIDATE_INT);
            if ($periodo === null || !$id) {
                fallar('Datos inválidos.');
            }
            $pagado = !empty($entrada['pagado']);
            $pdo->prepare('UPDATE pagos SET pagado_en = ?, pagado_por = ? WHERE servicio_id = ? AND periodo = ?')
                ->execute([$pagado ? date('Y-m-d') : null, $pagado ? $admin['id'] : null, $id, $periodo]);
            responder(['ok' => true]);

        case 'guardar_servicio':
            $periodo    = periodo_valido($entrada['periodo'] ?? null);
            $nombre     = trim((string)($entrada['nombre'] ?? ''));
            $detalle    = trim((string)($entrada['detalle'] ?? ''));
            $referencia = trim((string)($entrada['referencia'] ?? ''));
            $vence      = (string)($entrada['vencimiento'] ?? '');
            $id         = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT) ?: null;

            if ($periodo === null) {
                fallar('Mes inválido.');
            }
            if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 80) {
                fallar('Escribí el nombre del servicio (entre 2 y 80 letras).', 422);
            }
            if (mb_strlen($detalle) > 80 || mb_strlen($referencia) > 60) {
                fallar('El detalle o el número de referencia son demasiado largos.', 422);
            }
            $f = DateTime::createFromFormat('!Y-m-d', $vence);
            if (!$f || $f->format('Y-m-d') !== $vence || $f->format('Y-m') !== $periodo) {
                fallar('Elegí una fecha de vencimiento dentro del mes que estás viendo.', 422);
            }
            $dia = (int)$f->format('j');

            $pdo->beginTransaction();
            if ($id) {
                $pdo->prepare('UPDATE servicios SET nombre = ?, detalle = ?, referencia = ?, dia_vencimiento = ? WHERE id = ? AND activo = 1')
                    ->execute([$nombre, $detalle ?: null, $referencia ?: null, $dia, $id]);
            } else {
                $pdo->prepare('INSERT INTO servicios (nombre, detalle, referencia, dia_vencimiento) VALUES (?, ?, ?, ?)')
                    ->execute([$nombre, $detalle ?: null, $referencia ?: null, $dia]);
                $id = (int)$pdo->lastInsertId();
            }
            $pdo->prepare(
                'INSERT INTO pagos (servicio_id, periodo, vencimiento) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE vencimiento = VALUES(vencimiento)'
            )->execute([$id, $periodo, $vence]);
            $pdo->commit();
            responder(['ok' => true, 'id' => $id]);

        case 'borrar_servicio':
            $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                fallar('Datos inválidos.');
            }
            // Se da de baja y se quitan los meses sin pagar; los pagos hechos quedan como historial.
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE servicios SET activo = 0 WHERE id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM pagos WHERE servicio_id = ? AND pagado_en IS NULL')->execute([$id]);
            $pdo->commit();
            responder(['ok' => true]);

        case 'leer_factura':
            [$config, $base64, $tipo] = preparar_lectura($entrada);
            responder(['ok' => true, 'factura' => leer_factura_con_claude($config, $base64, $tipo)]);

        case 'ingresos':
            $periodo = periodo_valido($_GET['periodo'] ?? date('Y-m'));
            if ($periodo === null) {
                fallar('Mes inválido.');
            }
            ing_tabla($pdo);
            responder(ing_resumen($pdo, $periodo));

        case 'guardar_ingresos':
            ing_tabla($pdo);
            ing_guardar($pdo, $admin, $entrada);

        case 'editar_ingreso':
            ing_editar($pdo, $entrada);

        case 'borrar_ingreso':
            ing_borrar($pdo, $entrada);

        case 'leer_ingresos':
            [$config, $base64, $tipo] = preparar_lectura($entrada);
            ing_tabla($pdo);
            responder(['ok' => true, 'lectura' => ing_leer_foto($pdo, $config, $base64, $tipo)]);

        default:
            fallar('Acción desconocida.', 404);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Panel finanzas - error: ' . $e->getMessage());
    fallar('No pudimos completar la operación. Intentá de nuevo en unos minutos.', 500);
}
