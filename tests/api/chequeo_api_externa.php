<?php
/**
 * API externa servidor-a-servidor (api_externa.php), probada por HTTP sin PHPUnit:
 *   php tests/api/chequeo_api_externa.php
 *
 * Copia la app a una carpeta temporal, crea dos clientes (alfa y beta) con PDFs de texto real
 * y el MISMO código en ambos, levanta `php -S` y comprueba: 401 sin clave / clave mala /
 * revocada / cliente desactivado, aislamiento entre clientes, búsqueda voraz, enlaces de PDF
 * que descargan (sin exponer rutas), PDF unificado con cajas de resaltado y límite 429.
 * Sale con código 1 si algo falla. Nunca toca clients/ del repo.
 */
$raiz = dirname(__DIR__, 2);
$fallos = 0;
function ok(bool $c, string $msg): void { global $fallos; echo ($c ? 'OK    ' : 'FALLA ') . $msg . "\n"; if (!$c) $fallos++; }

if (trim((string) shell_exec('command -v pdfunite')) === '' || trim((string) shell_exec('command -v pdftotext')) === '') {
    echo "OMITIDO: falta poppler-utils (pdfunite/pdftotext)\n";
    exit(0);
}

$app = sys_get_temp_dir() . '/kt_api_' . bin2hex(random_bytes(4));
exec('mkdir -p ' . escapeshellarg($app) . ' && cd ' . escapeshellarg($raiz)
    . ' && tar --exclude=./.git --exclude=./clients -cf - . | tar -xf - -C ' . escapeshellarg($app), $o, $rc);
if ($rc !== 0) { fwrite(STDERR, "No se pudo copiar la app\n"); exit(1); }

// --- Datos: alfa (2 documentos) y beta (1), con el mismo código COD-777 en ambos
$setup = <<<'PHP'
<?php
chdir($argv[1]);
require 'config.php';
require 'helpers/tenant.php';
require 'helpers/api_externa.php';
require 'vendor/autoload.php';
$relleno = str_repeat('Texto de relleno para que la hoja cuente como hoja con texto propio. ', 5);
function mkpdf(string $ruta, array $hojas, string $relleno): void {
    $t = new TCPDF(); $t->SetFont('helvetica', '', 10);
    foreach ($hojas as $txt) { $t->AddPage(); $t->MultiCell(0, 5, $relleno . $txt, 0, 'L'); }
    @mkdir(dirname($ruta), 0777, true);
    file_put_contents($ruta, $t->Output('', 'S'));
}
$datos = [
    'alfa' => [['MAN-A1', ['nada aqui', 'Ref: COD-777 y ALFA-111 en esta hoja'], ['COD-777', 'ALFA-111']],
               ['MAN-A2', ['Solo ALFA-222 aparece aqui'], ['ALFA-222']]],
    'beta' => [['MAN-B1', ['COD-777 de BETA, secreto de beta'], ['COD-777']]],
];
foreach ($datos as $cod => $docs) {
    create_client_structure($cod, "Cliente $cod", password_hash("clave-$cod", PASSWORD_DEFAULT), "Titulo $cod");
    $db = open_client_db($cod);
    foreach ($docs as $i => [$num, $hojas, $codigos]) {
        $rel = "manifiesto/doc_{$cod}_$i.pdf";
        mkpdf(CLIENTS_DIR . "/$cod/uploads/$rel", $hojas, $relleno);
        $db->prepare("INSERT INTO documentos (tipo, numero, fecha, ruta_archivo) VALUES ('manifiesto', ?, '2026-01-01', ?)")->execute([$num, $rel]);
        $id = (int) $db->lastInsertId();
        foreach ($codigos as $c) $db->prepare('INSERT INTO codigos (documento_id, codigo) VALUES (?, ?)')->execute([$id, $c]);
    }
}
// Un documento sin PDF en alfa (ruta pendiente)
$db = open_client_db('alfa');
$db->exec("INSERT INTO documentos (tipo, numero, fecha, ruta_archivo) VALUES ('declaracion', 'DEC-SINPDF', '2025-01-01', 'pending')");
$db->exec("INSERT INTO codigos (documento_id, codigo) VALUES (" . $db->lastInsertId() . ", 'SINPDF-9')");
$claves = [];
foreach (['alfa', 'beta', 'alfa_revocada', 'alfa_limite', 'alfa_unif'] as $k) {
    $cl = explode('_', $k)[0];
    $claves[$k] = kt_api_crear_clave($centralDb, $cl, "prueba $k");
}
kt_api_revocar_clave($centralDb, (int) $centralDb->query("SELECT id FROM api_claves WHERE etiqueta='prueba alfa_revocada'")->fetchColumn());
file_put_contents($argv[1] . '/_claves.json', json_encode($claves));
echo 'ok';
PHP;
file_put_contents("$app/_setup.php", $setup);
$r = trim((string) shell_exec('php ' . escapeshellarg("$app/_setup.php") . ' ' . escapeshellarg($app) . ' 2>&1'));
ok($r === 'ok', 'preparar clientes alfa y beta con PDFs' . ($r === 'ok' ? '' : ": $r"));
$K = json_decode((string) @file_get_contents("$app/_claves.json"), true) ?: [];
unlink("$app/_setup.php");
$h = fopen("$app/clients/central.db", 'rb'); $contenido = stream_get_contents($h); fclose($h);
ok(strpos($contenido, $K['alfa'] ?? 'x') === false, 'la clave en claro no está guardada en central.db (solo su hash)');

$puerto = 20000 + random_int(0, 999);
$srv = proc_open("php -S 127.0.0.1:$puerto -t " . escapeshellarg($app),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $app);
$base = "http://127.0.0.1:$puerto";
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $puerto); $i++) usleep(100000);

function api(string $base, ?string $clave, array $cuerpo, string $metodo = 'POST', array $cab = []): array {
    $ch = curl_init("$base/api_externa.php");
    $hs = ['Content-Type: application/json'] + ($clave !== null ? [1 => "Authorization: Bearer $clave"] : []);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => array_merge($hs, $cab)]);
    if ($metodo === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($cuerpo));
    $resp = (string) curl_exec($ch);
    $n = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $cabeceras = substr($resp, 0, $n);
    return ['code' => $code, 'raw' => substr($resp, $n), 'json' => json_decode(substr($resp, $n), true), 'cab' => $cabeceras];
}
function bajar(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $b = (string) curl_exec($ch);
    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $c, 'body' => $b];
}

try {
    // --- Autenticación
    $r = api($base, null, ['action' => 'estado']);
    ok($r['code'] === 401 && ($r['json']['ok'] ?? null) === false, 'sin clave: 401');
    ok(api($base, 'kt_' . str_repeat('0', 40), ['action' => 'estado'])['code'] === 401, 'clave inventada: 401');
    ok(api($base, $K['alfa_revocada'], ['action' => 'estado'])['code'] === 401, 'clave revocada: 401');
    $r = api($base, $K['alfa'], [], 'GET');
    ok($r['code'] === 405, 'GET no se acepta (405)');
    $r = api($base, $K['alfa'], ['action' => 'estado']);
    ok($r['code'] === 200 && $r['json']['cliente'] === 'alfa' && $r['json']['nombre'] === 'Cliente alfa', 'estado con clave de alfa');
    echo '      RESPUESTA estado: ' . trim($r['raw']) . "\n";
    // X-Api-Key también vale
    $ch = curl_init("$base/api_externa.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'action=estado',
        CURLOPT_HTTPHEADER => ['X-Api-Key: ' . $K['beta']]]);
    $j = json_decode((string) curl_exec($ch), true); curl_close($ch);
    ok(($j['cliente'] ?? '') === 'beta', 'X-Api-Key y formulario también funcionan (beta)');
    ok(api($base, $K['alfa'], ['action' => 'borrar'])['code'] === 400, 'acción desconocida: 400');
    ok(api($base, $K['alfa'], ['action' => 'voraz'])['code'] === 400, 'sin códigos: 400');
    ok(api($base, $K['alfa'], ['action' => 'voraz', 'codigos' => array_map(fn($i) => "C$i-000", range(1, 501))])['code'] === 400, 'más de 500 códigos: 400');
    $r = api($base, $K['alfa'], ['action' => 'estado'], 'POST', ['Origin: https://otra.app']);
    ok(stripos($r['cab'], 'access-control-') === false, 'sin cabeceras CORS');

    // --- Voraz y aislamiento
    $r = api($base, $K['alfa'], ['action' => 'voraz', 'codigos' => "COD-777\nALFA-222\nSINPDF-9\nNOEXISTE-5"]);
    $j = $r['json'];
    echo '      RESPUESTA voraz: ' . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    $nums = array_column($j['documentos'] ?? [], 'numero');
    sort($nums);
    ok($r['code'] === 200 && $nums === ['DEC-SINPDF', 'MAN-A1', 'MAN-A2'], 'alfa: voraz devuelve sus documentos (' . implode(',', $nums) . ')');
    ok(($j['no_encontrados'] ?? null) === ['NOEXISTE-5'], 'alfa: no_encontrados = [NOEXISTE-5]');
    ok(strpos($r['raw'], 'MAN-B1') === false && strpos($r['raw'], 'BETA') === false, 'alfa no ve documentos de beta (mismo código COD-777)');
    // (el enlace firmado lleva la ruta relativa a clients/ dentro de su firma; nunca la ruta del disco ni ruta_archivo)
    $sinUrls = preg_replace('#"pdf_url":"[^"]*"#', '', $r['raw']);
    ok(strpos($sinUrls, 'ruta_archivo') === false && strpos($sinUrls, 'uploads') === false && strpos($r['raw'], $app) === false
        && strpos($sinUrls, 'doc_alfa') === false, 'la respuesta no expone rutas');
    $sinpdf = array_values(array_filter($j['documentos'], fn($d) => $d['numero'] === 'DEC-SINPDF'))[0] ?? [];
    ok(($sinpdf['tiene_pdf'] ?? null) === false && array_key_exists('pdf_url', $sinpdf) && $sinpdf['pdf_url'] === null, 'documento sin PDF: tiene_pdf false, pdf_url null');
    $a1 = array_values(array_filter($j['documentos'], fn($d) => $d['numero'] === 'MAN-A1'))[0] ?? [];
    ok(!empty($a1['pdf_url']) && strpos($a1['pdf_url'], "$base/pdf.php?") === 0, 'pdf_url es absoluto y firmado');
    $d = bajar($a1['pdf_url'] ?? '');
    ok($d['code'] === 200 && strpos($d['body'], '%PDF') === 0, 'pdf_url descarga un PDF (200, %PDF)');
    $r = api($base, $K['beta'], ['action' => 'voraz', 'codigos' => ['COD-777']]);
    ok(array_column($r['json']['documentos'] ?? [], 'numero') === ['MAN-B1'] && strpos($r['raw'], 'MAN-A1') === false, 'beta solo ve lo suyo');
    // anotado como búsqueda sin resultado con origen api
    $n = (new PDO("sqlite:$app/clients/alfa/alfa.db"))->query("SELECT COUNT(*) FROM busquedas_sin_resultado WHERE origen='api' AND codigo='NOEXISTE-5'")->fetchColumn();
    ok((int) $n === 1, 'la búsqueda sin resultado quedó anotada con origen "api"');

    // --- Unificado + resaltado
    $r = api($base, $K['alfa_unif'], ['action' => 'unificado', 'codigos' => ['COD-777', 'ALFA-111', 'ALFA-222', 'NOEXISTE-5']]);
    $j = $r['json'];
    echo '      RESPUESTA unificado: ' . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    ok($r['code'] === 200 && !empty($j['pdf_url']) && $j['paginas'] === 2 && $j['hojas_originales'] === 3 && $j['hojas_omitidas'] === 1,
        'unificado: 2 hojas de 3 (la hoja sin códigos se omite)');
    ok(($j['sin_cubrir'] ?? null) === ['NOEXISTE-5'], 'unificado: sin_cubrir = [NOEXISTE-5]');
    $u = bajar($j['pdf_url'] ?? '');
    ok($u['code'] === 200 && strpos($u['body'], '%PDF') === 0, 'el PDF unificado se descarga (200, %PDF)');
    $cajas = [];
    foreach ($j['resaltado'] ?? [] as $pg) foreach ($pg['cajas'] as $c) $cajas[$c['codigo']][] = $pg['pagina'];
    ok(isset($cajas['COD-777']) && isset($cajas['ALFA-111']) && isset($cajas['ALFA-222']), 'hay cajas de resaltado para COD-777, ALFA-111 y ALFA-222');
    $pg1 = $j['resaltado'][0] ?? [];
    ok(($pg1['ancho'] ?? 0) > 100 && ($pg1['alto'] ?? 0) > 100 && ($pg1['cajas'][0]['w'] ?? 0) > 0, 'cada hoja trae ancho/alto y cajas con tamaño');
    ok(strpos(json_encode($j), $app) === false, 'sin rutas del disco en la respuesta');
    $r = api($base, $K['beta'], ['action' => 'unificado', 'codigos' => ['COD-777']]);
    ok(($r['json']['hojas_originales'] ?? 0) === 1 && array_column($r['json']['documentos'] ?? [], 'numero') === ['MAN-B1'], 'unificado de beta usa solo documentos de beta');
    $r = api($base, $K['beta'], ['action' => 'unificado', 'codigos' => ['NOEXISTE-1']]);
    ok(($r['json']['ok'] ?? null) === true && array_key_exists('pdf_url', $r['json']) && $r['json']['pdf_url'] === null, 'unificado sin documentos: ok con pdf_url null');

    // --- Límites por clave
    $hist = [];
    for ($i = 0; $i < 11; $i++) $hist[] = api($base, $K['alfa_unif'], ['action' => 'unificado', 'codigos' => ['NOEXISTE-1']]);
    // ya se gastaron 2 unificados arriba: del 9.º al 11.º intento de este bucle debe haber 429
    $c429 = array_filter($hist, fn($x) => $x['code'] === 429);
    ok(count($c429) >= 1 && strpos(reset($c429)['cab'], 'Retry-After:') !== false, 'unificado: más de 10 por minuto devuelve 429 con Retry-After');
    $ultimo = null;
    for ($i = 0; $i < 61; $i++) $ultimo = api($base, $K['alfa_limite'], ['action' => 'estado']);
    ok($ultimo['code'] === 429 && ($ultimo['json']['retry_after'] ?? 0) > 0, 'la petición 61 en un minuto devuelve 429');
    ok(api($base, $K['alfa'], ['action' => 'estado'])['code'] === 200, 'el límite es por clave: otra clave sigue funcionando');

    // --- Cliente desactivado
    (new PDO("sqlite:$app/clients/central.db"))->exec("UPDATE control_clientes SET activo = 0 WHERE codigo = 'beta'");
    ok(api($base, $K['beta'], ['action' => 'estado'])['code'] === 401, 'cliente desactivado: 401');
    ok(api($base, $K['alfa'], ['action' => 'estado'])['code'] === 200, 'alfa sigue funcionando');

    // --- CLI
    $cli = shell_exec('KT_CLIENTS_DIR=' . escapeshellarg("$app/clients") . ' php ' . escapeshellarg("$app/tools/api_clave.php") . ' listar alfa 2>&1');
    ok(strpos((string) $cli, 'prueba alfa_revocada') !== false && strpos((string) $cli, 'REVOCADA') !== false && strpos((string) $cli, $K['alfa']) === false,
        'tools/api_clave.php listar muestra las claves sin la clave');
} finally {
    proc_terminate($srv);
    shell_exec('rm -rf ' . escapeshellarg($app));
}
exit($fallos ? 1 : 0);
