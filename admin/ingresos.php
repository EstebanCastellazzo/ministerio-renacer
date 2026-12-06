<?php
/**
 * Diezmos y ofrendas.
 *   - Físico: lo que entra en cada reunión. Se agrupa por día; diezmos y misiones llevan el
 *     detalle de cada persona, la ofrenda va como total. Cada día puede guardar el total del
 *     cuaderno para controlar que la suma coincida.
 *   - Mercado Pago: transferencias del resumen de cuenta. Se suman al mes de su fecha.
 * Lo usa admin/api.php (que ya verificó sesión de administrador y CSRF).
 */
declare(strict_types=1);

const ING_CANALES = ['fisico', 'mp'];
const ING_TIPOS   = ['diezmo', 'ofrenda', 'mision', 'otro'];
const ING_MAX_POR_CARGA = 250;

/** Las tablas se crean solas la primera vez, así no hay que pasar por phpMyAdmin. */
function ing_tabla(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ingresos (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            canal        ENUM('fisico','mp') NOT NULL,
            fecha        DATE         NOT NULL,
            tipo         ENUM('diezmo','ofrenda','mision','otro') NOT NULL,
            persona      VARCHAR(80)  NULL,
            monto        DECIMAL(12,2) NOT NULL,
            referencia   VARCHAR(40)  NULL,
            cargado_por  INT UNSIGNED NULL,
            creado_en    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_fecha (fecha),
            KEY idx_canal_fecha (canal, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ingresos_dias (
            fecha           DATE          NOT NULL,
            total_cuaderno  DECIMAL(12,2) NOT NULL,
            PRIMARY KEY (fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function ing_fecha_valida($fecha): ?string
{
    if (!is_string($fecha)) {
        return null;
    }
    $f = DateTime::createFromFormat('!Y-m-d', $fecha);
    if (!$f || $f->format('Y-m-d') !== $fecha) {
        return null;
    }
    return ($fecha >= '2020-01-01' && $fecha <= date('Y-m-d', strtotime('+31 days'))) ? $fecha : null;
}

/** Devuelve el movimiento limpio, o un texto con el motivo por el que no es válido. */
function ing_validar($m, ?string $fechaFija = null)
{
    if (!is_array($m)) {
        return 'Datos inválidos.';
    }
    $fecha = $fechaFija ?? ing_fecha_valida($m['fecha'] ?? null);
    if ($fecha === null) {
        return 'Hay un movimiento sin fecha o con una fecha fuera de rango.';
    }
    $tipo = (string)($m['tipo'] ?? '');
    if (!in_array($tipo, ING_TIPOS, true)) {
        return 'Elegí el tipo de cada movimiento.';
    }
    $monto = $m['monto'] ?? null;
    if (!is_int($monto) && !is_float($monto)) {
        return 'Escribí el monto de cada movimiento.';
    }
    $monto = round((float)$monto, 2);
    if ($monto <= 0 || $monto > 9999999999) {
        return 'El monto tiene que ser mayor que cero.';
    }
    $persona = trim((string)($m['persona'] ?? ''));
    if (mb_strlen($persona) > 80) {
        return 'Hay un nombre demasiado largo (máximo 80 letras).';
    }
    $referencia = mb_substr(trim((string)($m['referencia'] ?? '')), 0, 40);
    return ['fecha' => $fecha, 'tipo' => $tipo, 'monto' => $monto, 'persona' => $persona ?: null, 'referencia' => $referencia ?: null];
}

/** Movimientos del mes + totales del cuaderno + serie de 13 meses + acumulados del año. */
function ing_resumen(PDO $pdo, string $periodo): array
{
    $inicioMes = $periodo . '-01';
    $finMes    = date('Y-m-d', strtotime($inicioMes . ' +1 month'));

    $lista = $pdo->prepare(
        'SELECT id, canal, fecha, tipo, persona, monto FROM ingresos
         WHERE fecha >= ? AND fecha < ? ORDER BY fecha, monto DESC, id'
    );
    $lista->execute([$inicioMes, $finMes]);
    $movimientos = array_map(static function (array $f): array {
        $f['id']    = (int)$f['id'];
        $f['monto'] = (float)$f['monto'];
        return $f;
    }, $lista->fetchAll());

    $cuad = $pdo->prepare('SELECT fecha, total_cuaderno FROM ingresos_dias WHERE fecha >= ? AND fecha < ?');
    $cuad->execute([$inicioMes, $finMes]);
    $cuadernos = [];
    foreach ($cuad as $f) {
        $cuadernos[$f['fecha']] = (float)$f['total_cuaderno'];
    }

    // 13 meses: los 12 del gráfico y el mismo mes del año anterior para comparar.
    $desde = date('Y-m-d', strtotime($inicioMes . ' -12 months'));
    $suma  = $pdo->prepare(
        "SELECT DATE_FORMAT(fecha, '%Y-%m') AS periodo, tipo, SUM(monto) AS total
         FROM ingresos WHERE fecha >= ? AND fecha < ? GROUP BY periodo, tipo"
    );
    $suma->execute([$desde, $finMes]);
    $porMes = [];
    foreach ($suma as $f) {
        $porMes[$f['periodo']][$f['tipo']] = (float)$f['total'];
    }
    $serie = [];
    for ($i = 12; $i >= 0; $i--) {
        $p     = date('Y-m', strtotime($inicioMes . " -$i months"));
        $fila  = ['periodo' => $p];
        $total = 0.0;
        foreach (ING_TIPOS as $t) {
            $fila[$t] = $porMes[$p][$t] ?? 0.0;
            $total   += $fila[$t];
        }
        $fila['total'] = round($total, 2);
        $serie[]       = $fila;
    }

    // Acumulado enero → este mes, contra el mismo tramo del año anterior.
    $acumulado = $pdo->prepare('SELECT COALESCE(SUM(monto), 0) FROM ingresos WHERE fecha >= ? AND fecha < ?');
    $anio      = (int)substr($periodo, 0, 4);
    $acumulado->execute([$anio . '-01-01', $finMes]);
    $esteAnio = (float)$acumulado->fetchColumn();
    $acumulado->execute([($anio - 1) . '-01-01', date('Y-m-d', strtotime($finMes . ' -1 year'))]);
    $anioAnterior = (float)$acumulado->fetchColumn();

    return [
        'ok'                      => true,
        'periodo'                 => $periodo,
        'hoy'                     => date('Y-m-d'),
        'movimientos'             => $movimientos,
        'cuadernos'               => (object)$cuadernos,
        'serie'                   => $serie,
        'acumulado'               => $esteAnio,
        'acumulado_anio_anterior' => $anioAnterior,
    ];
}

/**
 * Guarda una tanda. Físico: todos los movimientos van a 'fecha' y se puede guardar el total
 * del cuaderno de ese día. Mercado Pago: cada movimiento trae su fecha.
 */
function ing_guardar(PDO $pdo, array $admin, array $entrada): void
{
    $canal = (string)($entrada['canal'] ?? '');
    if (!in_array($canal, ING_CANALES, true)) {
        fallar('Datos inválidos.');
    }
    $fechaDia = null;
    $cuaderno = null;
    $tocaCuaderno = false;
    if ($canal === 'fisico') {
        $fechaDia = ing_fecha_valida($entrada['fecha'] ?? null);
        if ($fechaDia === null) {
            fallar('Elegí la fecha del día que estás cargando.', 422);
        }
        if (array_key_exists('total_cuaderno', $entrada)) {
            $tocaCuaderno = true;
            $cuaderno     = monto_o_null($entrada['total_cuaderno']);
        }
    }
    $filas = $entrada['movimientos'] ?? [];
    if (!is_array($filas) || (!$filas && !$tocaCuaderno)) {
        fallar('No hay movimientos para guardar.');
    }
    if (count($filas) > ING_MAX_POR_CARGA) {
        fallar('Son demasiados movimientos juntos. Guardalos en tandas de hasta ' . ING_MAX_POR_CARGA . '.');
    }
    $limpios = [];
    foreach ($filas as $fila) {
        $m = ing_validar($fila, $fechaDia);
        if (is_string($m)) {
            fallar($m, 422);
        }
        $limpios[] = $m;
    }

    $pdo->beginTransaction();
    $alta = $pdo->prepare('INSERT INTO ingresos (canal, fecha, tipo, persona, monto, referencia, cargado_por) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($limpios as $m) {
        $alta->execute([$canal, $m['fecha'], $m['tipo'], $m['persona'], $m['monto'], $m['referencia'], $admin['id']]);
    }
    if ($tocaCuaderno) {
        if ($cuaderno === null) {
            $pdo->prepare('DELETE FROM ingresos_dias WHERE fecha = ?')->execute([$fechaDia]);
        } else {
            $pdo->prepare('INSERT INTO ingresos_dias (fecha, total_cuaderno) VALUES (?, ?) ON DUPLICATE KEY UPDATE total_cuaderno = VALUES(total_cuaderno)')
                ->execute([$fechaDia, $cuaderno]);
        }
    }
    $pdo->commit();
    responder(['ok' => true, 'guardados' => count($limpios)]);
}

function ing_editar(PDO $pdo, array $entrada): void
{
    $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT);
    $m  = ing_validar($entrada);
    if (!$id) {
        fallar('Datos inválidos.');
    }
    if (is_string($m)) {
        fallar($m, 422);
    }
    $pdo->prepare('UPDATE ingresos SET fecha = ?, tipo = ?, persona = ?, monto = ? WHERE id = ?')
        ->execute([$m['fecha'], $m['tipo'], $m['persona'], $m['monto'], $id]);
    responder(['ok' => true]);
}

function ing_borrar(PDO $pdo, array $entrada): void
{
    $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) {
        fallar('Datos inválidos.');
    }
    $pdo->prepare('DELETE FROM ingresos WHERE id = ?')->execute([$id]);
    responder(['ok' => true]);
}

/** Borra todo lo físico de un día (con su total de cuaderno) o todo Mercado Pago de un mes, para volver a cargarlo. */
function ing_borrar_grupo(PDO $pdo, array $entrada): void
{
    $canal = (string)($entrada['canal'] ?? '');
    $pdo->beginTransaction();
    if ($canal === 'fisico' && ($fecha = ing_fecha_valida($entrada['fecha'] ?? null)) !== null) {
        $pdo->prepare("DELETE FROM ingresos WHERE canal = 'fisico' AND fecha = ?")->execute([$fecha]);
        $pdo->prepare('DELETE FROM ingresos_dias WHERE fecha = ?')->execute([$fecha]);
    } elseif ($canal === 'mp' && ($periodo = periodo_valido($entrada['periodo'] ?? null)) !== null) {
        $pdo->prepare("DELETE FROM ingresos WHERE canal = 'mp' AND fecha >= ? AND fecha < ?")
            ->execute([$periodo . '-01', date('Y-m-d', strtotime($periodo . '-01 +1 month'))]);
    } else {
        $pdo->rollBack();
        fallar('Datos inválidos.');
    }
    $pdo->commit();
    responder(['ok' => true]);
}

function ing_limpiar_persona($v): string
{
    return mb_substr(trim((string)preg_replace('/\s+/u', ' ', is_string($v) ? $v : '')), 0, 80);
}

/**
 * Lee con Claude las fotos de un día: el cuaderno con los totales y la planilla con el
 * detalle por persona. Devuelve los movimientos para revisar antes de guardar.
 */
function ing_leer_dia(PDO $pdo, array $config, array $archivos): array
{
    $esquema = [
        'type'       => 'object',
        'properties' => [
            'es_valido'      => ['type' => 'boolean', 'description' => 'true si las fotos muestran diezmos u ofrendas de una reunión y se pueden leer.'],
            'fecha'          => ['type' => 'string', 'description' => 'Fecha de la reunión en formato AAAA-MM-DD. Vacío si no figura.'],
            'total_cuaderno' => ['type' => 'number', 'description' => 'Total general del día tal como está escrito (suma de diezmos, ofrendas y misiones). 0 si no hay un total general escrito.'],
            'movimientos'    => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo'    => ['type' => 'string', 'enum' => ING_TIPOS],
                        'persona' => ['type' => 'string', 'description' => 'Nombre de quien aportó, tal como está escrito. Vacío para la ofrenda general o cuando no hay nombre.'],
                        'monto'   => ['type' => 'number', 'description' => 'Importe en pesos, como número con punto decimal y sin separador de miles.'],
                    ],
                    'required'             => ['tipo', 'persona', 'monto'],
                    'additionalProperties' => false,
                ],
            ],
            'notas' => ['type' => 'string', 'description' => 'Una o dos frases en español rioplatense para quien revisa: qué estaba dudoso o ilegible, o si las sumas no coinciden con los totales escritos. Vacío si no hay nada que aclarar.'],
        ],
        'required'             => ['es_valido', 'fecha', 'total_cuaderno', 'movimientos', 'notas'],
        'additionalProperties' => false,
    ];

    $instrucciones = "Sos el asistente del panel de finanzas de una iglesia en Argentina. "
        . "Te paso las fotos de lo que se recibió en efectivo en una reunión: suele haber una hoja de cuaderno con los totales del día "
        . "y una planilla con el detalle de cuánto diezmó cada persona. Todas las fotos son del mismo día. Hoy es " . date('Y-m-d') . ".\n\n"
        . "Cómo armar los movimientos:\n"
        . "- Diezmos (tipo \"diezmo\"): un movimiento por cada persona, con su nombre tal como está escrito y su importe.\n"
        . "- Ofrenda general (tipo \"ofrenda\"): se cuenta sin detalle. Devolvé un solo movimiento con el total y la persona vacía.\n"
        . "- Ofrenda de misiones (tipo \"mision\"): un movimiento por cada persona que figure. Si solo está el total, un movimiento con la persona vacía.\n"
        . "- Cualquier otro ingreso que figure aparte (tipo \"otro\"): un movimiento con una descripción corta en el campo persona.\n"
        . "- Si de los diezmos o de misiones solo tenés el total y no el detalle por persona, devolvé un movimiento con ese total y la persona vacía.\n"
        . "- No repitas: si una persona aparece en la planilla y también en el cuaderno con el mismo importe, es un solo movimiento. "
        . "Los totales y subtotales escritos no son movimientos.\n"
        . "- total_cuaderno: el total general del día tal como está escrito. No lo calcules vos; si no está escrito, poné 0.\n"
        . "- Montos: en Argentina el punto separa miles y la coma los decimales (1.234,50 es mil doscientos treinta y cuatro con cincuenta). Devolvelos como número: 1234.5.\n"
        . "- Fecha: viene como día/mes/año. Si falta el año, usá el más reciente que no quede en el futuro. Si no hay fecha, dejala vacía.\n"
        . "- Si un nombre o un importe no se lee con seguridad, copiá lo que se entienda y avisá en las notas cuál es. "
        . "Si un importe es directamente ilegible, dejá ese renglón afuera y avisá. Una persona revisa todo antes de guardar.\n"
        . "- Si las fotos no muestran ingresos de este tipo o no se pueden leer, respondé es_valido en false y movimientos vacío.";

    $r = claude_extraer($config, $archivos, $instrucciones, $esquema, 8000, 110);

    $fecha = ing_fecha_valida($r['fecha'] ?? null) ?? '';
    $existe = $pdo->prepare("SELECT COUNT(*) FROM ingresos WHERE canal = 'fisico' AND fecha = ? AND tipo = ? AND monto = ? AND COALESCE(persona, '') = ?");
    $movimientos = [];
    foreach (is_array($r['movimientos'] ?? null) ? $r['movimientos'] : [] as $m) {
        if (!is_array($m) || count($movimientos) >= ING_MAX_POR_CARGA) {
            continue;
        }
        $monto = is_numeric($m['monto'] ?? null) ? round((float)$m['monto'], 2) : 0.0;
        if ($monto <= 0) {
            continue;
        }
        $tipo    = in_array($m['tipo'] ?? '', ING_TIPOS, true) ? $m['tipo'] : 'otro';
        $persona = ing_limpiar_persona($m['persona'] ?? '');
        $duplicado = false;
        if ($fecha !== '') {
            $existe->execute([$fecha, $tipo, $monto, $persona]);
            $duplicado = (int)$existe->fetchColumn() > 0;
        }
        $movimientos[] = ['fecha' => $fecha, 'tipo' => $tipo, 'persona' => $persona, 'monto' => $monto, 'duplicado' => $duplicado];
    }

    return [
        'es_valido'      => !empty($r['es_valido']) && count($movimientos) > 0,
        'fecha'          => $fecha,
        'total_cuaderno' => monto_o_null(is_numeric($r['total_cuaderno'] ?? null) ? (float)$r['total_cuaderno'] : null),
        'movimientos'    => $movimientos,
        'notas'          => mb_substr(trim((string)($r['notas'] ?? '')), 0, 400),
    ];
}

/**
 * Lee con Claude un resumen de cuenta de Mercado Pago (PDF o fotos) y devuelve la plata que
 * entró, con persona y fecha. Lo que ya estaba cargado se saltea, así se puede subir el
 * resumen del mismo mes varias veces.
 */
function ing_leer_mp(PDO $pdo, array $config, array $archivos): array
{
    $esquema = [
        'type'       => 'object',
        'properties' => [
            'es_valido'   => ['type' => 'boolean', 'description' => 'true si el archivo es un resumen o listado de movimientos de una cuenta y se puede leer.'],
            'movimientos' => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'fecha'      => ['type' => 'string', 'description' => 'Fecha del movimiento en formato AAAA-MM-DD.'],
                        'persona'    => ['type' => 'string', 'description' => 'Nombre de quien envió el dinero, tal como figura. Vacío si no figura.'],
                        'monto'      => ['type' => 'number', 'description' => 'Importe recibido en pesos, positivo, con punto decimal y sin separador de miles.'],
                        'tipo'       => ['type' => 'string', 'enum' => ING_TIPOS, 'description' => 'diezmo, ofrenda o mision solo si la descripción o el concepto lo dice. Si no, otro.'],
                        'referencia' => ['type' => 'string', 'description' => 'Número de operación o ID del movimiento, si figura. Vacío si no.'],
                    ],
                    'required'             => ['fecha', 'persona', 'monto', 'tipo', 'referencia'],
                    'additionalProperties' => false,
                ],
            ],
            'notas' => ['type' => 'string', 'description' => 'Una o dos frases en español rioplatense para quien revisa: qué período cubre, qué dejaste afuera y cualquier dato dudoso. Vacío si no hay nada que aclarar.'],
        ],
        'required'             => ['es_valido', 'movimientos', 'notas'],
        'additionalProperties' => false,
    ];

    $instrucciones = "Sos el asistente del panel de finanzas de una iglesia en Argentina. "
        . "Te paso el resumen de cuenta de Mercado Pago de la iglesia (PDF o fotos). Necesito la lista del dinero que ENTRÓ por transferencias "
        . "o pagos de personas, porque son diezmos y ofrendas. Hoy es " . date('Y-m-d') . ".\n\n"
        . "Qué incluir y qué no:\n"
        . "- Incluí cada ingreso de dinero enviado por una persona: transferencias recibidas, dinero recibido, cobros.\n"
        . "- Dejá afuera todo lo que sea salida de dinero (pagos, compras, transferencias enviadas, retiros), comisiones, impuestos, retenciones, "
        . "rendimientos o intereses, devoluciones y movimientos entre cuentas propias. No los listes.\n"
        . "- Un movimiento por cada ingreso, sin agrupar ni sumar, con la fecha en que figura.\n"
        . "- Persona: el nombre de quien envió, tal como figura en el resumen.\n"
        . "- Tipo: usá \"diezmo\", \"ofrenda\" o \"mision\" solo cuando el concepto o la descripción del movimiento lo diga. "
        . "Si no lo dice, usá \"otro\": después una persona lo clasifica a mano. No adivines por el importe.\n"
        . "- Referencia: el número de operación o ID del movimiento si figura; sirve para no cargar dos veces lo mismo.\n"
        . "- Montos: en Argentina el punto separa miles y la coma los decimales. Devolvelos como número positivo: 1234.5.\n"
        . "- Fechas: vienen como día/mes/año o \"12 de diciembre\". Si falta el año, tomalo del encabezado del resumen.\n"
        . "- Si el archivo no es un resumen de cuenta o no se puede leer, respondé es_valido en false y movimientos vacío.";

    $r = claude_extraer($config, $archivos, $instrucciones, $esquema, 16000, 170);

    $porRef   = $pdo->prepare("SELECT COUNT(*) FROM ingresos WHERE canal = 'mp' AND referencia = ?");
    $porDatos = $pdo->prepare("SELECT COUNT(*) FROM ingresos WHERE canal = 'mp' AND fecha = ? AND monto = ? AND COALESCE(persona, '') = ?");
    $movimientos = [];
    $omitidos    = 0;
    $vistos      = [];
    foreach (is_array($r['movimientos'] ?? null) ? $r['movimientos'] : [] as $m) {
        if (!is_array($m) || count($movimientos) >= ING_MAX_POR_CARGA) {
            continue;
        }
        $monto = is_numeric($m['monto'] ?? null) ? round((float)$m['monto'], 2) : 0.0;
        $fecha = ing_fecha_valida($m['fecha'] ?? null);
        if ($monto <= 0 || $fecha === null) {
            continue;
        }
        $persona    = ing_limpiar_persona($m['persona'] ?? '');
        $referencia = mb_substr(trim((string)($m['referencia'] ?? '')), 0, 40);
        if ($referencia !== '') {
            if (isset($vistos[$referencia])) {
                continue; // el mismo movimiento repetido entre páginas
            }
            $vistos[$referencia] = true;
            $porRef->execute([$referencia]);
            $yaEsta = (int)$porRef->fetchColumn() > 0;
        } else {
            $porDatos->execute([$fecha, $monto, $persona]);
            $yaEsta = (int)$porDatos->fetchColumn() > 0;
        }
        if ($yaEsta) {
            $omitidos++;
            continue;
        }
        $movimientos[] = [
            'fecha'      => $fecha,
            'tipo'       => in_array($m['tipo'] ?? '', ING_TIPOS, true) ? $m['tipo'] : 'otro',
            'persona'    => $persona,
            'monto'      => $monto,
            'referencia' => $referencia,
        ];
    }

    return [
        'es_valido'   => !empty($r['es_valido']),
        'movimientos' => $movimientos,
        'omitidos'    => $omitidos,
        'notas'       => mb_substr(trim((string)($r['notas'] ?? '')), 0, 400),
    ];
}
