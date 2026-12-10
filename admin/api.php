<?php
/**
 * API del panel de Finanzas. Responde siempre JSON.
 *   GET  api.php?accion=mes&periodo=AAAA-MM | ingresos&periodo=AAAA-MM | factura_archivo&id=N
 *   POST api.php?accion=login | logout | marcar | guardar_servicio | borrar_servicio | leer_factura
 *        | revisar_correo | resolver_recibida | guardar_qr
 *        | guardar_ingresos | guardar_cuaderno | editar_ingreso | borrar_ingreso | borrar_grupo_ingresos | leer_dia | leer_mp
 * Todo salvo "login" exige sesión de administrador; los POST exigen además el token CSRF.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/claude.php';
require __DIR__ . '/servicios.php';
require __DIR__ . '/correo.php';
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

/**
 * Valida los archivos subidos para leer con Claude y descuenta una lectura del tope diario.
 * Devuelve [config, archivos], con cada archivo como ['base64' => ..., 'tipo' => mime].
 */
function preparar_lectura(array $entrada, int $maxArchivos = 1): array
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

    // Un archivo ({archivo, tipo}) o varios ({archivos: [{archivo, tipo}, ...]}).
    $crudos = $entrada['archivos'] ?? [['archivo' => $entrada['archivo'] ?? '', 'tipo' => $entrada['tipo'] ?? '']];
    if (!is_array($crudos) || !$crudos || count($crudos) > $maxArchivos) {
        fallar($maxArchivos === 1 ? 'Subí un solo archivo.' : 'Subí entre 1 y ' . $maxArchivos . ' fotos o archivos por vez.', 422);
    }
    $archivos = [];
    $pesoTotal = 0;
    foreach ($crudos as $crudo) {
        $tipo   = is_array($crudo) ? (string)($crudo['tipo'] ?? '') : '';
        $base64 = is_array($crudo) ? (string)($crudo['archivo'] ?? '') : '';
        if (!in_array($tipo, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            fallar('Subí fotos (JPG, PNG o WebP) o un PDF.', 415);
        }
        $binario = base64_decode($base64, true);
        if ($binario === false || $binario === '') {
            fallar('No pudimos leer el archivo. Probá de nuevo.');
        }
        if (strlen($binario) > 5 * 1024 * 1024) {
            fallar('Un archivo pesa más de 5 MB. Probá con una foto más chica.', 413);
        }
        if ((new finfo(FILEINFO_MIME_TYPE))->buffer($binario) !== $tipo) {
            fallar('El archivo no parece ser una foto o un PDF válido.', 415);
        }
        $pesoTotal += strlen($binario);
        $archivos[] = ['base64' => $base64, 'tipo' => $tipo];
    }
    unset($binario);
    if ($pesoTotal > 12 * 1024 * 1024) {
        fallar('Los archivos juntos pesan más de 12 MB. Subilos en dos tandas.', 413);
    }

    $_SESSION['lecturas']++;
    session_write_close(); // la llamada tarda: no bloquear otras pestañas
    set_time_limit(200);
    return [$config, $archivos];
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
            srv_preparar($pdo);
            generar_mes($pdo, $periodo);

            $lista = $pdo->prepare(
                'SELECT s.id, s.nombre, s.detalle, s.referencia, p.vencimiento, p.pagado_en, p.monto,
                        a.id AS archivo_id, a.tipo AS archivo_tipo, a.qr,
                        (SELECT MAX(p2.pagado_en) FROM pagos p2
                          WHERE p2.servicio_id = s.id AND p2.periodo <= p.periodo) AS ultimo_pago
                 FROM pagos p
                 JOIN servicios s ON s.id = p.servicio_id
                 LEFT JOIN facturas_archivos a ON a.id = (
                     SELECT MAX(a2.id) FROM facturas_archivos a2 WHERE a2.servicio_id = s.id AND a2.periodo = p.periodo)
                 WHERE p.periodo = ?
                 ORDER BY p.vencimiento, s.nombre'
            );
            $lista->execute([$periodo]);

            // Primer pago del mes anterior: base del recordatorio "ya pasó un mes".
            $anterior = date('Y-m', strtotime($periodo . '-01 -1 month'));
            $primer   = $pdo->prepare('SELECT MIN(pagado_en) FROM pagos WHERE periodo = ?');
            $primer->execute([$anterior]);
            $gastoAnterior = $pdo->prepare('SELECT COALESCE(SUM(monto), 0) FROM pagos WHERE periodo = ?');
            $gastoAnterior->execute([$anterior]);

            // Facturas que llegaron por email y no se pudieron asociar solas a un servicio.
            $recibidas = $pdo->query(
                "SELECT r.id, DATE(r.recibido_en) AS recibido, r.remitente, r.asunto, r.servicio, r.empresa, r.referencia,
                        r.vencimiento, r.monto, r.nota,
                        (SELECT MAX(a.id) FROM facturas_archivos a WHERE a.recibida_id = r.id) AS archivo_id
                 FROM facturas_recibidas r WHERE r.estado = 'pendiente' ORDER BY r.recibido_en DESC LIMIT 20"
            )->fetchAll();

            responder([
                'ok'                   => true,
                'periodo'              => $periodo,
                'hoy'                  => date('Y-m-d'),
                'servicios'            => array_map(static function (array $f): array {
                    $f['id']    = (int)$f['id'];
                    $f['monto'] = $f['monto'] === null ? null : (float)$f['monto'];
                    $f['archivo_id'] = $f['archivo_id'] === null ? null : (int)$f['archivo_id'];
                    $qr      = $f['qr'] === null ? null : json_decode((string)$f['qr'], true);
                    $f['qr'] = is_array($qr) ? array_values(array_filter($qr, 'is_string')) : null;
                    return $f;
                }, $lista->fetchAll()),
                'primer_pago_anterior' => $primer->fetchColumn() ?: null,
                'gasto_anterior'       => (float)$gastoAnterior->fetchColumn(),
                'recibidas'            => array_map(static function (array $f): array {
                    $f['id']    = (int)$f['id'];
                    $f['monto'] = $f['monto'] === null ? null : (float)$f['monto'];
                    $f['archivo_id'] = $f['archivo_id'] === null ? null : (int)$f['archivo_id'];
                    return $f;
                }, $recibidas),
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
            $monto = null;
            if (($entrada['monto'] ?? null) !== null) {
                $monto = monto_o_null($entrada['monto']);
                if ($monto === null) {
                    fallar('El monto tiene que ser un número mayor que cero, o quedar vacío.', 422);
                }
            }
            srv_preparar($pdo);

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
                'INSERT INTO pagos (servicio_id, periodo, vencimiento, monto) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE vencimiento = VALUES(vencimiento), monto = VALUES(monto)'
            )->execute([$id, $periodo, $vence, $monto]);
            // Si venía de una factura recibida por email, deja de estar pendiente.
            $recibida = filter_var($entrada['recibida_id'] ?? null, FILTER_VALIDATE_INT);
            $archivo  = filter_var($entrada['archivo_id'] ?? null, FILTER_VALIDATE_INT);
            if ($recibida && !$archivo) {
                $busca = $pdo->prepare('SELECT id FROM facturas_archivos WHERE recibida_id = ? ORDER BY id DESC LIMIT 1');
                $busca->execute([$recibida]);
                $archivo = $busca->fetchColumn() ?: null;
            }
            if ($archivo) {
                srv_vincular_archivo($pdo, (int)$archivo, (int)$id, $periodo);
            }
            if ($recibida) {
                $pdo->prepare("UPDATE facturas_recibidas SET estado = 'aplicada', servicio_id = ? WHERE id = ? AND estado = 'pendiente'")
                    ->execute([$id, $recibida]);
            }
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
            [$config, $archivos] = preparar_lectura($entrada);
            $factura = leer_factura_con_claude($config, $archivos);
            if ($factura['es_factura']) {
                srv_preparar($pdo);
                $factura['archivo_id'] = srv_guardar_archivo($pdo, $archivos[0]['base64'], $archivos[0]['tipo']);
            }
            responder(['ok' => true, 'factura' => $factura]);

        case 'factura_archivo':
            // Devuelve el archivo original de una factura (solo administradores).
            $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                fallar('Datos inválidos.');
            }
            srv_preparar($pdo);
            $busca = $pdo->prepare('SELECT tipo, datos FROM facturas_archivos WHERE id = ?');
            $busca->execute([$id]);
            $a = $busca->fetch();
            if (!$a || !in_array($a['tipo'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
                fallar('No encontramos esa factura.', 404);
            }
            header('Content-Type: ' . $a['tipo']);
            header('Content-Length: ' . strlen($a['datos']));
            header('Content-Disposition: inline; filename="factura.' . ($a['tipo'] === 'application/pdf' ? 'pdf' : substr($a['tipo'], 6)) . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            echo $a['datos'];
            exit;

        case 'guardar_qr':
            // El navegador busca el QR dentro de la factura y guarda lo que dice, para no repetir la búsqueda.
            $id    = filter_var($entrada['archivo_id'] ?? null, FILTER_VALIDATE_INT);
            $lista = $entrada['qr'] ?? null;
            if (!$id || !is_array($lista) || count($lista) > 4) {
                fallar('Datos inválidos.');
            }
            $limpios = [];
            foreach ($lista as $texto) {
                if (!is_string($texto) || $texto === '' || strlen($texto) > 2500) {
                    fallar('Datos inválidos.');
                }
                $limpios[] = $texto;
            }
            $pdo->prepare('UPDATE facturas_archivos SET qr = ? WHERE id = ?')
                ->execute([json_encode($limpios, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
            responder(['ok' => true]);

        case 'revisar_correo':
            session_write_close();
            set_time_limit(280);
            $r = correo_revisar($pdo, fin_config());
            if (!$r['ok']) {
                fallar($r['mensaje'], 502);
            }
            responder(['ok' => true, 'mensaje' => $r['mensaje']]);

        case 'resolver_recibida':
            $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                fallar('Datos inválidos.');
            }
            $pdo->prepare("UPDATE facturas_recibidas SET estado = 'descartada' WHERE id = ? AND estado = 'pendiente'")->execute([$id]);
            $pdo->prepare('DELETE FROM facturas_archivos WHERE recibida_id = ?')->execute([$id]);
            responder(['ok' => true]);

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

        case 'guardar_cuaderno':
            ing_tabla($pdo);
            ing_guardar_cuaderno($pdo, $entrada);

        case 'editar_ingreso':
            ing_editar($pdo, $entrada);

        case 'borrar_ingreso':
            ing_borrar($pdo, $entrada);

        case 'borrar_grupo_ingresos':
            ing_borrar_grupo($pdo, $entrada);

        case 'leer_dia':
            [$config, $archivos] = preparar_lectura($entrada, 4);
            ing_tabla($pdo);
            responder(['ok' => true, 'lectura' => ing_leer_dia($pdo, $config, $archivos)]);

        case 'leer_mp':
            [$config, $archivos] = preparar_lectura($entrada, 4);
            ing_tabla($pdo);
            responder(['ok' => true, 'lectura' => ing_leer_mp($pdo, $config, $archivos)]);

        default:
            fallar('Acción desconocida.', 404);
    }
} catch (ClaudeError $e) {
    fallar($e->getMessage(), $e->getCode() ?: 502);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Panel finanzas - error: ' . $e->getMessage());
    fallar('No pudimos completar la operación. Intentá de nuevo en unos minutos.', 500);
}
