<?php
/**
 * Diezmos y ofrendas: tabla, validación, resumen por mes y lectura de fotos.
 * Lo usa admin/api.php (que ya verificó sesión de administrador y CSRF).
 */
declare(strict_types=1);

const ING_TIPOS  = ['diezmo', 'ofrenda', 'otro'];
const ING_MEDIOS = ['efectivo', 'transferencia', 'otro'];
const ING_MAX_POR_CARGA = 60;

/** La tabla se crea sola la primera vez, así no hay que pasar por phpMyAdmin. */
function ing_tabla(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ingresos (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            fecha        DATE         NOT NULL,
            tipo         ENUM('diezmo','ofrenda','otro')          NOT NULL,
            medio        ENUM('efectivo','transferencia','otro')  NOT NULL DEFAULT 'efectivo',
            monto        DECIMAL(12,2) NOT NULL,
            detalle      VARCHAR(120) NULL,
            cargado_por  INT UNSIGNED NULL,
            creado_en    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_fecha (fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/** Devuelve el movimiento limpio, o un texto con el motivo por el que no es válido. */
function ing_validar($m)
{
    if (!is_array($m)) {
        return 'Datos inválidos.';
    }
    $fecha = (string)($m['fecha'] ?? '');
    $f     = DateTime::createFromFormat('!Y-m-d', $fecha);
    if (!$f || $f->format('Y-m-d') !== $fecha) {
        return 'Elegí la fecha de cada movimiento.';
    }
    if ($fecha < '2020-01-01' || $fecha > date('Y-m-d', strtotime('+31 days'))) {
        return 'Hay una fecha fuera de rango (' . $f->format('d/m/Y') . ').';
    }
    $tipo  = (string)($m['tipo'] ?? '');
    $medio = (string)($m['medio'] ?? '');
    if (!in_array($tipo, ING_TIPOS, true) || !in_array($medio, ING_MEDIOS, true)) {
        return 'Elegí el tipo y el medio de cada movimiento.';
    }
    $monto = $m['monto'] ?? null;
    if (!is_int($monto) && !is_float($monto)) {
        return 'Escribí el monto de cada movimiento.';
    }
    $monto = round((float)$monto, 2);
    if ($monto <= 0 || $monto > 9999999999) {
        return 'El monto tiene que ser mayor que cero.';
    }
    $detalle = trim((string)($m['detalle'] ?? ''));
    if (mb_strlen($detalle) > 120) {
        return 'El detalle es demasiado largo (máximo 120 letras).';
    }
    return ['fecha' => $fecha, 'tipo' => $tipo, 'medio' => $medio, 'monto' => $monto, 'detalle' => $detalle ?: null];
}

/** Movimientos del mes + serie de 13 meses + acumulados del año, para armar el resumen. */
function ing_resumen(PDO $pdo, string $periodo): array
{
    $inicioMes = $periodo . '-01';
    $finMes    = date('Y-m-d', strtotime($inicioMes . ' +1 month'));

    $lista = $pdo->prepare(
        'SELECT id, fecha, tipo, medio, monto, detalle FROM ingresos
         WHERE fecha >= ? AND fecha < ? ORDER BY fecha DESC, id DESC'
    );
    $lista->execute([$inicioMes, $finMes]);
    $movimientos = array_map(static function (array $f): array {
        $f['id']    = (int)$f['id'];
        $f['monto'] = (float)$f['monto'];
        return $f;
    }, $lista->fetchAll());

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
        $p    = date('Y-m', strtotime($inicioMes . " -$i months"));
        $fila = ['periodo' => $p];
        foreach (ING_TIPOS as $t) {
            $fila[$t] = $porMes[$p][$t] ?? 0.0;
        }
        $fila['total'] = round($fila['diezmo'] + $fila['ofrenda'] + $fila['otro'], 2);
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
        'serie'                   => $serie,
        'acumulado'               => $esteAnio,
        'acumulado_anio_anterior' => $anioAnterior,
    ];
}

function ing_guardar(PDO $pdo, array $admin, array $entrada): void
{
    $filas = $entrada['movimientos'] ?? null;
    if (!is_array($filas) || !$filas) {
        fallar('No hay movimientos para guardar.');
    }
    if (count($filas) > ING_MAX_POR_CARGA) {
        fallar('Son demasiados movimientos juntos. Guardalos en tandas de hasta ' . ING_MAX_POR_CARGA . '.');
    }
    $limpios = [];
    foreach ($filas as $fila) {
        $m = ing_validar($fila);
        if (is_string($m)) {
            fallar($m, 422);
        }
        $limpios[] = $m;
    }
    $pdo->beginTransaction();
    $alta = $pdo->prepare('INSERT INTO ingresos (fecha, tipo, medio, monto, detalle, cargado_por) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($limpios as $m) {
        $alta->execute([$m['fecha'], $m['tipo'], $m['medio'], $m['monto'], $m['detalle'], $admin['id']]);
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
    $pdo->prepare('UPDATE ingresos SET fecha = ?, tipo = ?, medio = ?, monto = ?, detalle = ? WHERE id = ?')
        ->execute([$m['fecha'], $m['tipo'], $m['medio'], $m['monto'], $m['detalle'], $id]);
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

/**
 * Lee con Claude una foto o PDF (planilla de conteo, comprobante de transferencia,
 * anotación) y devuelve los movimientos para que la persona los revise antes de guardar.
 */
function ing_leer_foto(PDO $pdo, array $config, string $base64, string $tipoArchivo): array
{
    $esquema = [
        'type'       => 'object',
        'properties' => [
            'es_valido'   => ['type' => 'boolean', 'description' => 'true si el archivo muestra diezmos, ofrendas u otros ingresos de la iglesia y se puede leer.'],
            'movimientos' => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'fecha'   => ['type' => 'string', 'description' => 'Fecha del ingreso en formato AAAA-MM-DD. Vacío si no figura.'],
                        'tipo'    => ['type' => 'string', 'enum' => ING_TIPOS],
                        'medio'   => ['type' => 'string', 'enum' => ING_MEDIOS],
                        'monto'   => ['type' => 'number', 'description' => 'Importe en pesos, como número con punto decimal y sin separador de miles.'],
                        'detalle' => ['type' => 'string', 'description' => 'Descripción corta y neutra, sin nombres de personas. Vacío si no hace falta.'],
                    ],
                    'required'             => ['fecha', 'tipo', 'medio', 'monto', 'detalle'],
                    'additionalProperties' => false,
                ],
            ],
            'notas' => ['type' => 'string', 'description' => 'Una o dos frases en español rioplatense para quien revisa: qué sumaste, qué estaba dudoso o ilegible. Vacío si no hay nada que aclarar.'],
        ],
        'required'             => ['es_valido', 'movimientos', 'notas'],
        'additionalProperties' => false,
    ];

    $instrucciones = "Sos el asistente del panel de finanzas de una iglesia en Argentina. "
        . "Te paso una foto o un PDF con diezmos, ofrendas u otros ingresos: puede ser la planilla de conteo de una reunión, "
        . "un comprobante de transferencia, un sobre o una anotación a mano. Necesito los movimientos para llevar el resumen mensual. "
        . "Hoy es " . date('Y-m-d') . ".\n\n"
        . "Cómo armar los movimientos:\n"
        . "- El panel lleva totales, no un registro por persona. Si la planilla lista aportes de varias personas, devolvé un solo movimiento "
        . "por cada combinación de fecha, tipo y medio. Si la planilla trae el total escrito, usá ese total; si no, sumá los renglones y decí en las notas cuántos sumaste.\n"
        . "- No copies nombres de personas en ningún campo: son datos sensibles y el resumen no los necesita. En el detalle poné algo neutro, "
        . "como \"Reunión del domingo\" o \"Transferencia\".\n"
        . "- Tipo: \"diezmo\" u \"ofrenda\" según lo que diga el documento. Si no lo aclara o es otra cosa (donación especial, venta, evento), usá \"otro\" y explicalo en el detalle.\n"
        . "- Medio: \"transferencia\" para comprobantes bancarios o de billeteras virtuales, \"efectivo\" para conteos de dinero en mano, \"otro\" si no se sabe.\n"
        . "- Montos: en Argentina el punto separa miles y la coma los decimales (1.234,50 es mil doscientos treinta y cuatro con cincuenta). Devolvelos como número: 1234.5.\n"
        . "- Fechas: vienen como día/mes/año. Si falta el año, usá el más reciente que no quede en el futuro. Si no hay fecha, dejala vacía.\n"
        . "- Si un importe no se lee con seguridad, no lo adivines: dejalo afuera y avisá en las notas. Una persona revisa todo antes de guardar.\n"
        . "- Si el archivo no muestra ingresos de este tipo o no se puede leer, respondé es_valido en false y movimientos vacío.";

    $r = claude_extraer($config, $base64, $tipoArchivo, $instrucciones, $esquema);

    $existe = $pdo->prepare('SELECT COUNT(*) FROM ingresos WHERE fecha = ? AND tipo = ? AND monto = ?');
    $movimientos = [];
    foreach (is_array($r['movimientos'] ?? null) ? $r['movimientos'] : [] as $m) {
        if (!is_array($m) || count($movimientos) >= ING_MAX_POR_CARGA) {
            continue;
        }
        $monto = is_numeric($m['monto'] ?? null) ? round((float)$m['monto'], 2) : 0.0;
        if ($monto <= 0) {
            continue;
        }
        $fecha = (string)($m['fecha'] ?? '');
        $f     = DateTime::createFromFormat('!Y-m-d', $fecha);
        if (!$f || $f->format('Y-m-d') !== $fecha) {
            $fecha = '';
        }
        $tipo  = in_array($m['tipo'] ?? '', ING_TIPOS, true) ? $m['tipo'] : 'otro';
        $medio = in_array($m['medio'] ?? '', ING_MEDIOS, true) ? $m['medio'] : 'otro';

        $duplicado = false;
        if ($fecha !== '') {
            $existe->execute([$fecha, $tipo, $monto]);
            $duplicado = (int)$existe->fetchColumn() > 0;
        }
        $movimientos[] = [
            'fecha'     => $fecha,
            'tipo'      => $tipo,
            'medio'     => $medio,
            'monto'     => $monto,
            'detalle'   => mb_substr(trim((string)($m['detalle'] ?? '')), 0, 120),
            'duplicado' => $duplicado,
        ];
    }

    return [
        'es_valido'   => !empty($r['es_valido']) && $movimientos,
        'movimientos' => $movimientos,
        'notas'       => mb_substr(trim((string)($r['notas'] ?? '')), 0, 400),
    ];
}
