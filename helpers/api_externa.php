<?php
/**
 * API externa servidor-a-servidor (api_externa.php): claves y límites.
 *
 * Otra aplicación (p. ej. "Visor Kino") llama a la búsqueda voraz, al PDF unificado y al
 * resaltado con una clave por cliente. La clave define el cliente: todo se hace con la base
 * y los PDFs de ESE cliente, nunca de otro.
 *
 * Solo se guarda el hash (sha256) de la clave en central.db (tabla api_claves, migración 3);
 * la clave en claro se muestra UNA vez al crearla y no se puede recuperar (si se pierde, se
 * revoca y se crea otra). Formato: "kt_" + 40 caracteres hexadecimales.
 */

const KT_API_LIMITE_GENERAL = 60;   // peticiones por minuto por clave
const KT_API_LIMITE_UNIFICADO = 10; // el PDF unificado es caro: menos por minuto
const KT_API_VENTANA = 60;          // segundos
const KT_API_MAX_CODIGOS = 500;

function kt_api_hash(string $clave): string
{
    return hash('sha256', $clave);
}

/** Crea una clave para el cliente y la devuelve en claro (única vez que existe). */
function kt_api_crear_clave(PDO $central, string $cliente, string $etiqueta = ''): string
{
    $clave = 'kt_' . bin2hex(random_bytes(20));
    $etiqueta = mb_substr(trim(preg_replace('/[\x00-\x1F]+/u', ' ', $etiqueta)), 0, 80, 'UTF-8');
    $central->prepare('INSERT INTO api_claves (client_code, hash, etiqueta) VALUES (?, ?, ?)')
        ->execute([$cliente, kt_api_hash($clave), $etiqueta]);
    return $clave;
}

/** Revoca una clave por id (queda en la lista como revocada). true si existía y estaba activa. */
function kt_api_revocar_clave(PDO $central, int $id, ?string $cliente = null): bool
{
    $sql = 'UPDATE api_claves SET activa = 0 WHERE id = ? AND activa = 1';
    $par = [$id];
    if ($cliente !== null) {
        $sql .= ' AND client_code = ?';
        $par[] = $cliente;
    }
    $st = $central->prepare($sql);
    $st->execute($par);
    return $st->rowCount() > 0;
}

/** Claves de un cliente SIN el hash: id, etiqueta, creada, ultimo_uso, activa. */
function kt_api_listar_claves(PDO $central, string $cliente): array
{
    $st = $central->prepare('SELECT id, etiqueta, creada, ultimo_uso, activa FROM api_claves WHERE client_code = ? ORDER BY id DESC');
    $st->execute([$cliente]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Clave que trae la petición: "Authorization: Bearer ..." o "X-Api-Key". '' si no hay. */
function kt_api_clave_de_peticion(): string
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $auth = (string) $v;
            }
        }
    }
    if (preg_match('/^Bearer\s+(\S+)\s*$/i', $auth, $m)) {
        return $m[1];
    }
    return trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
}

/**
 * Autentica la petición. Devuelve ['id' => clave, 'client_code' => ..., 'etiqueta' => ...]
 * o null si la clave falta, no existe, está revocada o su cliente no existe / está desactivado.
 * La búsqueda es por hash (columna UNIQUE): la clave en claro nunca se compara ni se guarda.
 */
function kt_api_autenticar(PDO $central, ?string $clave = null): ?array
{
    $clave = $clave ?? kt_api_clave_de_peticion();
    if ($clave === '' || strlen($clave) > 200) {
        return null;
    }
    $st = $central->prepare(
        'SELECT k.id, k.client_code, k.etiqueta, k.ultimo_uso FROM api_claves k
         JOIN control_clientes c ON c.codigo = k.client_code
         WHERE k.hash = ? AND k.activa = 1 AND c.activo = 1 LIMIT 1'
    );
    $st->execute([kt_api_hash($clave)]);
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        return null;
    }
    // Último uso con precisión de minuto (no escribir en central.db en cada petición)
    $ahora = date('Y-m-d H:i:s');
    if (substr((string) $fila['ultimo_uso'], 0, 16) !== substr($ahora, 0, 16)) {
        try {
            $central->prepare('UPDATE api_claves SET ultimo_uso = ? WHERE id = ?')->execute([$ahora, $fila['id']]);
        } catch (Throwable $e) { /* no es crítico */
        }
    }
    return ['id' => (int) $fila['id'], 'client_code' => $fila['client_code'], 'etiqueta' => $fila['etiqueta']];
}

/**
 * Límite por clave y por tipo de petición (ventana fija de $ventana segundos).
 * Contador en clients/logs/api_limites.json con bloqueo de archivo.
 *
 * @return int 0 si puede pasar; si no, los segundos que faltan para poder volver a llamar.
 */
function kt_api_limite(int $idClave, string $grupo, int $max, int $ventana = KT_API_VENTANA): int
{
    $dir = CLIENTS_DIR . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $fp = @fopen($dir . '/api_limites.json', 'c+');
    if (!$fp) {
        return 0; // sin dónde contar: no bloquear
    }
    flock($fp, LOCK_EX);
    $datos = json_decode((string) stream_get_contents($fp), true);
    $datos = is_array($datos) ? $datos : [];
    $ahora = time();
    foreach ($datos as $k => $d) { // limpiar ventanas vencidas
        if (!isset($d['reset']) || $d['reset'] <= $ahora) {
            unset($datos[$k]);
        }
    }
    $k = $idClave . ':' . $grupo;
    if (!isset($datos[$k])) {
        $datos[$k] = ['n' => 0, 'reset' => $ahora + $ventana];
    }
    $espera = 0;
    if ($datos[$k]['n'] >= $max) {
        $espera = max(1, $datos[$k]['reset'] - $ahora);
    } else {
        $datos[$k]['n']++;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($datos));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $espera;
}

/**
 * Lista de códigos de la petición: arreglo o texto con saltos de línea (en el texto se toma
 * la primera columna de cada línea, igual que la búsqueda voraz de la pantalla).
 * Devuelve null si algo no es válido.
 *
 * @return string[]|null
 */
function kt_api_parsear_codigos($entrada): ?array
{
    $lineas = [];
    if (is_string($entrada)) {
        foreach (preg_split('/[\r\n]+/', $entrada) as $l) {
            $p = preg_split('/\s+/', trim($l), 2);
            $lineas[] = (string) ($p[0] ?? '');
        }
    } elseif (is_array($entrada)) {
        foreach ($entrada as $c) {
            if (!is_string($c) && !is_int($c)) {
                return null;
            }
            $lineas[] = (string) $c;
        }
    } else {
        return null;
    }
    $codigos = [];
    foreach ($lineas as $c) {
        $c = normalize_code_token($c);
        if ($c === '') {
            continue;
        }
        if (mb_strlen($c, 'UTF-8') > 100 || preg_match('/[\x00-\x1F]/', $c)) {
            return null;
        }
        $codigos[$c] = true;
    }
    $codigos = array_map('strval', array_keys($codigos));
    return count($codigos) > KT_API_MAX_CODIGOS ? null : $codigos;
}
