<?php
/**
 * ⚙️ CONFIGURACIÓN DE LA BASE DE DATOS
 *
 * CÓMO USAR ESTE ARCHIVO:
 *   1. En el hosting (cPanel > Administrador de archivos), copiá este archivo
 *      y renombrá la copia a:  config.php
 *   2. Completá los 4 valores con los datos reales.
 *   3. ¡Listo! config.php nunca se sube a GitHub (está en .gitignore),
 *      así tu contraseña queda protegida.
 */
return [
    'host' => 'localhost',            // casi siempre es localhost
    'name' => 'renacer',              // nombre de la base (con prefijo si tu hosting lo agrega, ej: usuario_renacer)
    'user' => 'TU_USUARIO_MYSQL',     // cPanel > Bases de datos MySQL > Usuarios actuales
    'pass' => 'TU_CONTRASENA_MYSQL',

    // OPCIONAL — Panel de Finanzas: leer facturas con una foto.
    // Creá una API key en platform.claude.com (API keys > Create key) y pegala acá.
    // Si dejás esta línea comentada, el botón "Cargar con foto de la factura" no aparece.
    // 'anthropic_key' => 'sk-ant-...',

    // Opcional: casilla donde llegan las facturas de los servicios (ver docs/FINANZAS.md).
    // 'facturas_correo' => [
    //     'host'    => 'mail.tudominio.com',
    //     'usuario' => 'facturas@tudominio.com',
    //     'clave'   => 'LA_CONTRASEÑA_DE_LA_CASILLA',
    // ],
    // Opcional: solo si la revisión de la casilla se dispara por web en vez de por Cron Jobs.
    // 'cron_clave' => 'UNA_CLAVE_LARGA_AL_AZAR',
];
