<?php
/**
 * Claves de la API externa por línea de comandos (alternativa al botón "🔑 API" del panel).
 *
 *   php tools/api_clave.php crear <cliente> [etiqueta]   crea una clave y la muestra UNA vez
 *   php tools/api_clave.php listar <cliente>             claves del cliente (sin la clave)
 *   php tools/api_clave.php revocar <id>                 revoca una clave
 *
 * Guía: docs/API_EXTERNA.md
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers/tenant.php';
require_once __DIR__ . '/../helpers/api_externa.php';

$accion = $argv[1] ?? '';
$cliente = sanitize_code($argv[2] ?? '');
switch ($accion) {
    case 'crear':
        $st = $centralDb->prepare('SELECT COUNT(*) FROM control_clientes WHERE codigo = ?');
        $st->execute([$cliente]);
        if ($cliente === '' || !$st->fetchColumn()) {
            fwrite(STDERR, "El cliente '$cliente' no existe.\n");
            exit(1);
        }
        $clave = kt_api_crear_clave($centralDb, $cliente, $argv[3] ?? '');
        echo "Clave para '$cliente' (guárdela ahora, no se puede volver a ver):\n$clave\n";
        break;
    case 'listar':
        foreach (kt_api_listar_claves($centralDb, $cliente) as $k) {
            echo sprintf("#%d  %s  creada %s  último uso %s  %s\n", $k['id'], $k['etiqueta'] !== '' ? $k['etiqueta'] : '(sin etiqueta)',
                $k['creada'], $k['ultimo_uso'] ?: 'nunca', $k['activa'] ? 'activa' : 'REVOCADA');
        }
        break;
    case 'revocar':
        $ok = kt_api_revocar_clave($centralDb, (int) ($argv[2] ?? 0));
        echo $ok ? "Clave revocada.\n" : "No existe esa clave o ya estaba revocada.\n";
        exit($ok ? 0 : 1);
    default:
        fwrite(STDERR, "Uso: php tools/api_clave.php crear <cliente> [etiqueta] | listar <cliente> | revocar <id>\n");
        exit(1);
}
