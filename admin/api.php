<?php
/**
 * API del panel de Finanzas. Responde siempre JSON.
 *   GET  api.php?accion=mes&periodo=AAAA-MM
 *   POST api.php?accion=login | logout | marcar | guardar_servicio | borrar_servicio
 * Todo salvo "login" exige sesión de administrador; los POST exigen además el token CSRF.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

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

if (fin_config() === null) {
    fallar('El sitio no está configurado todavía (falta config.php).', 500);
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
