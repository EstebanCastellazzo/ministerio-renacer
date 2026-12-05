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

/** Credenciales de la base (config.php vive solo en el hosting). */
function fin_config(): ?array
{
    $ruta = __DIR__ . '/../config.php';
    return is_file($ruta) ? require $ruta : null;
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
