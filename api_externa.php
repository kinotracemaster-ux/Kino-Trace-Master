<?php
/**
 * API externa servidor-a-servidor: búsqueda voraz, PDF unificado y resaltado.
 * Documentación: docs/API_EXTERNA.md
 *
 * Sin sesión, sin CSRF y sin CORS: la llama otro servidor con una clave por cliente
 * ("Authorization: Bearer kt_..."). La clave define el cliente; todo se hace con la base
 * y los PDFs de ESE cliente. Responde siempre JSON, también ante errores fatales.
 * Acciones: estado, voraz, unificado. Solo POST (JSON o formulario).
 */

ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

function kt_api_responder(int $http, array $cuerpo, array $cabeceras = []): void
{
    while (ob_get_level()) {
        ob_end_clean();
    }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($cabeceras as $h) {
        header($h);
    }
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

// Errores: nunca se muestran detalles internos (van al log del servidor)
set_error_handler(function ($no, $msg, $archivo, $linea) {
    if (!(error_reporting() & $no) || $no === E_DEPRECATED || $no === E_USER_DEPRECATED) {
        return false;
    }
    error_log("api_externa: $msg en " . basename($archivo) . ":$linea");
    return true; // un aviso no corta la petición
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('api_externa fatal: ' . $e['message'] . ' en ' . basename($e['file']) . ':' . $e['line']);
        if (!headers_sent()) {
            kt_api_responder(500, ['ok' => false, 'error' => 'Error interno']);
        }
    }
});

try {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/helpers/tenant.php';
    require_once __DIR__ . '/helpers/search_engine.php';
    require_once __DIR__ . '/helpers/api_externa.php';

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        kt_api_responder(405, ['ok' => false, 'error' => 'Use POST'], ['Allow: POST']);
    }

    $auth = kt_api_autenticar($centralDb);
    if (!$auth) {
        kt_api_responder(401, ['ok' => false, 'error' => 'Clave inválida'], ['WWW-Authenticate: Bearer']);
    }
    $cliente = $auth['client_code'];

    // Entrada: JSON o formulario
    $entrada = $_POST;
    $crudo = (string) file_get_contents('php://input');
    if ($crudo !== '' && stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json') !== false) {
        $j = json_decode($crudo, true);
        if (!is_array($j)) {
            kt_api_responder(400, ['ok' => false, 'error' => 'JSON inválido']);
        }
        $entrada = $j;
    }
    $accion = (string) ($entrada['action'] ?? $entrada['accion'] ?? '');
    if (!in_array($accion, ['estado', 'voraz', 'unificado'], true)) {
        kt_api_responder(400, ['ok' => false, 'error' => 'Acción desconocida. Use: estado, voraz, unificado']);
    }

    // Límites por clave: 60/min en total y 10/min para el PDF unificado
    $espera = kt_api_limite($auth['id'], 'general', KT_API_LIMITE_GENERAL);
    if ($espera === 0 && $accion === 'unificado') {
        $espera = kt_api_limite($auth['id'], 'unificado', KT_API_LIMITE_UNIFICADO);
    }
    if ($espera > 0) {
        kt_api_responder(429, ['ok' => false, 'error' => 'Demasiadas peticiones', 'retry_after' => $espera], ['Retry-After: ' . $espera]);
    }

    if ($accion === 'estado') {
        $st = $centralDb->prepare('SELECT nombre FROM control_clientes WHERE codigo = ?');
        $st->execute([$cliente]);
        kt_api_responder(200, ['ok' => true, 'cliente' => $cliente, 'nombre' => (string) $st->fetchColumn()]);
    }

    $codigos = kt_api_parsear_codigos($entrada['codigos'] ?? null);
    if ($codigos === null || !$codigos) {
        kt_api_responder(400, ['ok' => false, 'error' => 'Envíe "codigos": lista o texto con un código por línea (máximo ' . KT_API_MAX_CODIGOS . ')']);
    }

    // URL absoluta del sitio para los enlaces firmados (la petición llegó por aquí)
    require_once __DIR__ . '/helpers/pdf_acceso.php';
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $base = ($https ? 'https://' : 'http://') . $host . '/';
    $ttl = 3600; // los enlaces valen al menos 1 h (kt_pdf_url redondea a la hora)

    $db = open_client_db($cliente);
    $res = greedy_search($db, $codigos);
    if (!empty($res['not_found'])) {
        kt_busquedas_sin_resultado($db, $res['not_found'], 'api');
    }

    // Documentos con su PDF (ruta absoluta solo dentro de este script: nunca sale en la respuesta)
    $docs = [];
    foreach ($res['documents'] as $d) {
        $ruta = resolve_pdf_path($cliente, $d);
        $ruta = ($ruta && is_file($ruta)) ? $ruta : null;
        $docs[] = ['d' => $d, 'ruta' => $ruta];
    }

    if ($accion === 'voraz') {
        $salida = [];
        foreach ($docs as $x) {
            $d = $x['d'];
            $salida[] = [
                'id' => $d['id'],
                'tipo' => $d['tipo'],
                'numero' => $d['numero'],
                'fecha' => $d['fecha'],
                'proveedor' => $d['proveedor'],
                'codigos' => $d['matched_codes'],
                'tiene_pdf' => $x['ruta'] !== null,
                'pdf_url' => $x['ruta'] ? kt_pdf_url($x['ruta'], $ttl, $base) : null,
            ];
        }
        kt_api_responder(200, ['ok' => true, 'documentos' => $salida, 'no_encontrados' => array_values($res['not_found'])]);
    }

    // ---- unificado ----
    $conPdf = array_values(array_filter($docs, fn($x) => $x['ruta'] !== null));
    $resumenDocs = array_map(fn($x) => ['id' => $x['d']['id'], 'numero' => $x['d']['numero'], 'tipo' => $x['d']['tipo']], $conPdf);
    $vacio = [
        'ok' => true, 'pdf_url' => null, 'paginas' => 0, 'hojas_originales' => 0, 'hojas_omitidas' => 0,
        'sin_cubrir' => array_values($res['not_found']), 'documentos' => $resumenDocs, 'resaltado' => [],
    ];
    if (!$conPdf) {
        kt_api_responder(200, $vacio);
    }

    if (is_file(__DIR__ . '/vendor/autoload.php')) {
        require_once __DIR__ . '/vendor/autoload.php';
    }
    require_once __DIR__ . '/helpers/unir_pdfs.php';
    require_once __DIR__ . '/helpers/pdf_extractor.php';
    require_once __DIR__ . '/helpers/cache_manager.php';
    require_once __DIR__ . '/helpers/ocr_highlight.php';

    // Carpeta temporal del cliente; los unificados de la API se borran a las 2 h (el enlace dura 1-2 h)
    $tempDir = CLIENTS_DIR . "/{$cliente}/uploads/temp/";
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0755, true);
    }
    foreach (glob($tempDir . 'unified_api_*.pdf') ?: [] as $viejo) {
        if (is_file($viejo) && filemtime($viejo) < time() - 7200) {
            @unlink($viejo);
        }
    }
    $salidaPdf = $tempDir . 'unified_api_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.pdf';
    $union = kt_unir_pdfs_minimo(array_column($conPdf, 'ruta'), $codigos, $salidaPdf, $cliente);
    if ($union['paginas'] < 1 || !is_file($salidaPdf)) {
        kt_api_responder(200, $vacio);
    }

    // Cajas de resaltado por hoja del PDF resultante (mismo motor y reglas del visor).
    // Hojas escaneadas se leen con OCR (lento): presupuesto de tiempo, el resto sale sin cajas.
    $resaltado = [];
    $completo = true;
    $limite = microtime(true) + 25;
    for ($n = 1; $n <= $union['paginas']; $n++) {
        if (microtime(true) > $limite) {
            $completo = false;
            break;
        }
        $pag = ocr_hl_get_page_words($cliente, $salidaPdf, $n);
        $cajas = [];
        if (!empty($pag['words'])) {
            foreach (ocr_hl_match_terms($pag['words'], $codigos)['highlights'] as $h) {
                $cajas[] = ['codigo' => $h['term'], 'x' => $h['x'], 'y' => $h['y'], 'w' => $h['w'], 'h' => $h['h']]
                    + (isset($h['via']) ? ['via' => $h['via']] : []) + (isset($h['otro']) ? ['otro' => $h['otro']] : []);
            }
        }
        $resaltado[] = [
            'pagina' => $n,
            'ancho' => (float) ($pag['image_width'] ?? 0),
            'alto' => (float) ($pag['image_height'] ?? 0),
            'cajas' => $cajas,
        ];
    }

    // Sin cubrir = no está en ningún documento (voraz) o en ninguna hoja con texto (sin repetir mayúsculas/minúsculas)
    $sinCubrir = $union['sin_cubrir'];
    $mayus = array_map('strtoupper', $sinCubrir);
    foreach ($res['not_found'] as $nf) {
        if (!in_array(strtoupper($nf), $mayus, true)) {
            $sinCubrir[] = $nf;
        }
    }

    kt_api_responder(200, [
        'ok' => true,
        'pdf_url' => kt_pdf_url($salidaPdf, $ttl, $base),
        'paginas' => $union['paginas'],
        'hojas_originales' => $union['originales'],
        'hojas_omitidas' => max(0, $union['originales'] - $union['paginas']),
        'sin_cubrir' => $sinCubrir,
        'documentos' => $resumenDocs,
        'resaltado_completo' => $completo,
        'resaltado' => $resaltado,
    ]);
} catch (Throwable $e) {
    error_log('api_externa: ' . $e->getMessage() . ' en ' . basename($e->getFile()) . ':' . $e->getLine());
    kt_api_responder(500, ['ok' => false, 'error' => 'Error interno']);
}
