<?php
/**
 * Tarea programada: revisa la casilla de facturas.
 * Se corre desde cPanel → Cron Jobs (ver docs/FINANZAS.md), o por web con la clave
 * 'cron_clave' de config.php:  https://tudominio.com/admin/cron.php?clave=...
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/claude.php';
require __DIR__ . '/servicios.php';
require __DIR__ . '/correo.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$config = fin_config();
if ($config === null) {
    http_response_code(500);
    exit("config.php no está listo.\n");
}
if (PHP_SAPI !== 'cli') {
    $clave = (string)($config['cron_clave'] ?? '');
    if (strlen($clave) < 16 || !hash_equals($clave, (string)($_GET['clave'] ?? ''))) {
        http_response_code(403);
        exit("No autorizado.\n");
    }
}

set_time_limit(280);
try {
    $r = correo_revisar(fin_pdo(), $config);
    echo $r['mensaje'], "\n";
} catch (Throwable $e) {
    error_log('Panel finanzas - cron: ' . $e->getMessage());
    http_response_code(500);
    echo "No se pudo revisar la casilla.\n";
}
