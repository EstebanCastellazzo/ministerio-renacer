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

function fin_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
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
    return (is_array($u) && ($u['rol'] ?? '') === 'admin') ? $u : null;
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
