<?php
/**
 * Funciones compartidas del panel de administración:
 * configuración, conexión a la base, sesión y permisos.
 */
declare(strict_types=1);

date_default_timezone_set('America/Argentina/Buenos_Aires');

const FIN_SESION_INACTIVA = 60 * 60 * 12;   // 12 h sin actividad cierra la sesión
const FIN_MAX_INTENTOS    = 8;              // intentos fallidos por IP...
const FIN_VENTANA_MIN     = 15;             // ...en esta cantidad de minutos
const FIN_MAX_LECTURAS_DIA = 40;            // facturas leídas con Claude por sesión y por día
const FIN_RECORDAR_DIAS    = 90;             // "mantener la sesión iniciada": días sin entrar hasta volver a pedir contraseña
const FIN_COOKIE_RECORDAR  = 'renacer_recordar';

/**
 * Credenciales de la base (config.php vive solo en el hosting).
 * Devuelve null si el archivo falta o está mal escrito; fin_config_error() dice por qué.
 */
function fin_config(): ?array
{
    static $leido = false, $config = null;
    if ($leido) {
        return $config;
    }
    $leido = true;
    $ruta  = __DIR__ . '/../config.php';
    if (!is_file($ruta)) {
        fin_config_error('No se encontró config.php en la carpeta principal del sitio.');
        return null;
    }
    try {
        ob_start();
        $valor = require $ruta;
        ob_end_clean(); // descarta texto suelto que haya quedado fuera del <?php
    } catch (Throwable $e) {
        ob_end_clean();
        // Solo se informa la línea: el mensaje de PHP puede citar el contenido (contraseñas, claves).
        fin_config_error('config.php tiene un error de escritura en la línea ' . $e->getLine() . '.');
        return null;
    }
    if (!is_array($valor) || !isset($valor['host'], $valor['name'], $valor['user'], $valor['pass'])) {
        fin_config_error('config.php no devuelve los datos esperados: tiene que terminar en "];" y conservar host, name, user y pass.');
        return null;
    }
    return $config = $valor;
}

/** Guarda o devuelve el motivo por el que config.php no se pudo usar. */
function fin_config_error(?string $nuevo = null): ?string
{
    static $error = null;
    if ($nuevo !== null) {
        $error = $nuevo;
    }
    return $error;
}

function fin_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = fin_config();
        if ($c === null) {
            throw new RuntimeException('Falta config.php');
        }
        $pdo = new PDO(
            'mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4',
            $c['user'],
            $c['pass'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}

function fin_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function fin_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = fin_https();
    session_name('renacer_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Cierre por inactividad.
    if (isset($_SESSION['visto']) && time() - $_SESSION['visto'] > FIN_SESION_INACTIVA) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['visto'] = time();
}

/** Devuelve el administrador con sesión iniciada, o null. */
function fin_admin(): ?array
{
    fin_sesion();
    $u = $_SESSION['usuario'] ?? null;
    if (is_array($u) && ($u['rol'] ?? '') === 'admin') {
        return $u;
    }
    return fin_recordar_restaurar();
}

/* ---------- "Mantener la sesión iniciada en este dispositivo" ----------
 * La cookie guarda "selector.validador". En la base queda el selector y solo el
 * hash del validador, así que leer la tabla no alcanza para entrar al panel.
 */

function fin_recordar_tabla(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sesiones_recordadas (
            id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
            usuario_id      INT UNSIGNED NOT NULL,
            selector        CHAR(24)     NOT NULL,
            validador_hash  CHAR(64)     NOT NULL,
            expira          DATETIME     NOT NULL,
            creado_en       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_selector (selector),
            KEY idx_usuario (usuario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function fin_recordar_cookie(string $valor, int $expira): void
{
    setcookie(FIN_COOKIE_RECORDAR, $valor, [
        'expires'  => $expira,
        'path'     => '/',
        'secure'   => fin_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Separa la cookie en [selector, validador] o devuelve null si no tiene la forma esperada. */
function fin_recordar_leer(): ?array
{
    $valor = (string)($_COOKIE[FIN_COOKIE_RECORDAR] ?? '');
    return preg_match('/^([a-f0-9]{24})\.([a-f0-9]{64})$/', $valor, $m) ? [$m[1], $m[2]] : null;
}

/** Al ingresar con la casilla marcada: deja este dispositivo recordado. */
function fin_recordar_crear(PDO $pdo, int $usuarioId): void
{
    fin_recordar_tabla($pdo);
    $pdo->exec('DELETE FROM sesiones_recordadas WHERE expira < NOW()');
    $selector  = bin2hex(random_bytes(12));
    $validador = bin2hex(random_bytes(32));
    $expira    = time() + FIN_RECORDAR_DIAS * 86400;
    $pdo->prepare('INSERT INTO sesiones_recordadas (usuario_id, selector, validador_hash, expira) VALUES (?, ?, ?, ?)')
        ->execute([$usuarioId, $selector, hash('sha256', $validador), date('Y-m-d H:i:s', $expira)]);
    fin_recordar_cookie($selector . '.' . $validador, $expira);
}

/** Si la sesión se cerró pero el dispositivo está recordado, vuelve a iniciarla sin pedir contraseña. */
function fin_recordar_restaurar(): ?array
{
    $partes = fin_recordar_leer();
    if ($partes === null || headers_sent()) {
        return null;
    }
    [$selector, $validador] = $partes;
    try {
        $pdo   = fin_pdo();
        $busca = $pdo->prepare(
            'SELECT r.id AS recordada_id, r.validador_hash, u.id, u.email, u.nombre, u.rol
             FROM sesiones_recordadas r
             JOIN usuarios u ON u.id = r.usuario_id
             WHERE r.selector = ? AND r.expira > NOW()'
        );
        $busca->execute([$selector]);
        $f = $busca->fetch();

        if (!$f || !hash_equals($f['validador_hash'], hash('sha256', $validador)) || $f['rol'] !== 'admin') {
            // Cookie vencida, alterada o de alguien que ya no es admin: se descarta.
            $pdo->prepare('DELETE FROM sesiones_recordadas WHERE selector = ?')->execute([$selector]);
            fin_recordar_cookie('', time() - 3600);
            return null;
        }

        // Cada vez que se usa, el plazo vuelve a empezar.
        $expira = time() + FIN_RECORDAR_DIAS * 86400;
        $pdo->prepare('UPDATE sesiones_recordadas SET expira = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', $expira), $f['recordada_id']]);
        fin_recordar_cookie($selector . '.' . $validador, $expira);

        session_regenerate_id(true);
        $_SESSION['usuario'] = ['id' => (int)$f['id'], 'email' => $f['email'], 'nombre' => $f['nombre'], 'rol' => $f['rol']];
        $_SESSION['csrf']    = bin2hex(random_bytes(32));
        return $_SESSION['usuario'];
    } catch (Throwable $e) {
        // Sin base o sin tabla todavía: se sigue como si no hubiera cookie.
        return null;
    }
}

/** Al salir: este dispositivo deja de estar recordado. */
function fin_recordar_olvidar(): void
{
    $partes = fin_recordar_leer();
    if ($partes === null) {
        return;
    }
    try {
        fin_pdo()->prepare('DELETE FROM sesiones_recordadas WHERE selector = ?')->execute([$partes[0]]);
    } catch (Throwable $e) {
        // La cookie se borra igual.
    }
    fin_recordar_cookie('', time() - 3600);
}

function fin_csrf(): string
{
    fin_sesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function fin_e(?string $texto): string
{
    return htmlspecialchars((string)$texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
