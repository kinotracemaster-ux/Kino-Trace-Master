<?php
/**
 * Configuración central para la aplicación multi‑cliente.
 *
 * Este archivo define los directorios base para almacenar los datos de cada
 * cliente y crea una base de datos SQLite central que mantiene un listado
 * de clientes registrados. Cada cliente tendrá su propio archivo de base
 * de datos SQLite dentro de su carpeta bajo el directorio `clients`.
 *
 * Este enfoque elimina la necesidad de un servidor MySQL externo, ya que
 * SQLite opera sobre archivos locales. Además, la portabilidad es total: un
 * respaldo de un cliente consiste simplemente en copiar su carpeta.
 */

// Ruta base del proyecto
define('BASE_DIR', __DIR__);
define('APP_VERSION', substr(md5_file(__FILE__), 0, 8)); // Cache buster estable basado en contenido

// Locale UTF-8 para caracteres (solo LC_CTYPE, no toca formato numérico).
// PHP 8 arranca en locale "C" y ahí escapeshellarg() BORRA los caracteres no ASCII:
// "PAÑALERA.pdf" llegaba a pdftotext/tesseract como "PAALERA.pdf" (archivo inexistente)
// y esos PDFs nunca se indexaban.
setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'es_ES.UTF-8', 'es_CO.UTF-8');

// Detectar HTTPS detrás de proxy (Railway/Cloudflare)
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
    $_SERVER['HTTPS'] = 'on';
}

define('APP_BRANCH', getenv('APP_BRANCH') ?: 'main'); // Rama activa (para indicador visual)

// Directorio donde se almacenan los datos de cada cliente
// KT_CLIENTS_DIR solo para tools/chequeo.php (prueba en una carpeta temporal);
// en producción no se define y se usa clients/.
define('CLIENTS_DIR', getenv('KT_CLIENTS_DIR') ?: BASE_DIR . DIRECTORY_SEPARATOR . 'clients');

// Archivo de base de datos central para almacenar información de clientes
// NOTA: Se coloca DENTRO de CLIENTS_DIR para que un solo volumen persista todo.
define('CENTRAL_DB', CLIENTS_DIR . DIRECTORY_SEPARATOR . 'central.db');

// Páginas que tardan más de 1 s quedan anotadas en clients/logs/lento.log (panel admin)
require_once BASE_DIR . '/helpers/registro_lento.php';
kt_lento_activar();

// Crear el directorio de clientes si no existe
if (!file_exists(CLIENTS_DIR)) {
    mkdir(CLIENTS_DIR, 0777, true);
}

// AUTO-INICIALIZACIÓN: Copiar estructura completa desde database_initial/
// Esto permite que Railway funcione deployando no solo central.db sino también
// las carpetas de clientes (ej: kino/kino.db)

/**
 * Copia recursiva de archivos y directorios
 */
function recursive_copy($src, $dst)
{
    $dir = opendir($src);
    @mkdir($dst, 0777, true);
    while (false !== ($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            if (is_dir($src . '/' . $file)) {
                recursive_copy($src . '/' . $file, $dst . '/' . $file);
            } else {
                // Solo copiar si no existe o si el destino tiene tamaño 0
                if (!file_exists($dst . '/' . $file) || filesize($dst . '/' . $file) == 0) {
                    copy($src . '/' . $file, $dst . '/' . $file);
                    chmod($dst . '/' . $file, 0666);
                }
            }
        }
    }
    closedir($dir);
}

// Ejecutar copia recursiva SOLO si es el primer arranque (no existe central.db)
// Esto evita la sobrecarga de escanear 100+ archivos en cada request
$initialDir = BASE_DIR . '/database_initial';
if (is_dir($initialDir) && !file_exists(CENTRAL_DB)) {
    recursive_copy($initialDir, CLIENTS_DIR);
}

// Conectar a la base de datos central (SQLite)
try {
    $centralDsn = 'sqlite:' . CENTRAL_DB;
    $centralDb = new PDO($centralDsn);
    $centralDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // MIGRACIONES DE central.db (misma regla que client_schema_migrations en
    // helpers/tenant.php): AGREGAR pasos al final, nunca editar uno publicado,
    // siempre idempotentes. La versión aplicada se guarda en PRAGMA user_version,
    // así una base al día no ejecuta nada (antes: ~8 consultas, 5 de ellas
    // fallando a propósito con "columna ya existe", en CADA request).
    $centralMigrations = [
        1 => function (PDO $centralDb): void {
            // Crear la tabla de control de clientes si aún no existe
            $centralDb->exec(
                "CREATE TABLE IF NOT EXISTS control_clientes (\n"
                . "    id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
                . "    codigo TEXT UNIQUE,\n"
                . "    nombre TEXT NOT NULL,\n"
                . "    password_hash TEXT NOT NULL,\n"
                . "    titulo TEXT,\n"
                . "    color_primario TEXT,\n"
                . "    color_secundario TEXT,\n"
                . "    activo INTEGER DEFAULT 1,\n"
                . "    fecha_creacion TEXT DEFAULT (datetime('now'))\n"
                . ");"
            );
            // Migración: agregar columnas de email y recuperación de contraseña
            $newColumns = [
                'email' => "ALTER TABLE control_clientes ADD COLUMN email TEXT",
                'reset_token' => "ALTER TABLE control_clientes ADD COLUMN reset_token TEXT",
                'reset_token_expiry' => "ALTER TABLE control_clientes ADD COLUMN reset_token_expiry TEXT",
                'subdominio' => "ALTER TABLE control_clientes ADD COLUMN subdominio TEXT",
                'password_plain' => "ALTER TABLE control_clientes ADD COLUMN password_plain TEXT",
            ];
            foreach ($newColumns as $col => $sql) {
                try {
                    $centralDb->exec($sql);
                } catch (PDOException $e) { /* columna ya existe */
                }
            }

            // Migración: tabla para contenido de página pública por cliente
            $centralDb->exec(
                "CREATE TABLE IF NOT EXISTS pagina_publica (
                    codigo TEXT PRIMARY KEY,
                    intro_titulo TEXT,
                    intro_texto TEXT,
                    instrucciones TEXT,
                    footer_texto TEXT,
                    footer_ubicacion TEXT,
                    footer_telefono TEXT,
                    footer_url TEXT,
                    aviso_legal TEXT
                )"
            );
        },
        // 2 — Funciones que se prenden o apagan por cliente (helpers/funciones.php)
        2 => function (PDO $centralDb): void {
            $centralDb->exec('CREATE TABLE IF NOT EXISTS funciones_cliente (
                codigo TEXT NOT NULL,
                funcion TEXT NOT NULL,
                activa INTEGER NOT NULL DEFAULT 1,
                PRIMARY KEY (codigo, funcion)
            )');
        },
        // 3 — Claves de la API externa servidor-a-servidor (helpers/api_externa.php).
        // Solo se guarda el hash (sha256) de la clave, nunca la clave.
        3 => function (PDO $centralDb): void {
            $centralDb->exec('CREATE TABLE IF NOT EXISTS api_claves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_code TEXT NOT NULL,
                hash TEXT NOT NULL UNIQUE,
                etiqueta TEXT NOT NULL DEFAULT \'\',
                creada TEXT NOT NULL DEFAULT (datetime(\'now\')),
                ultimo_uso TEXT,
                activa INTEGER NOT NULL DEFAULT 1
            )');
            $centralDb->exec('CREATE INDEX IF NOT EXISTS idx_api_claves_cliente ON api_claves (client_code)');
        },
    ];
    $centralVersion = (int) $centralDb->query('PRAGMA user_version')->fetchColumn();
    if ($centralVersion < max(array_keys($centralMigrations))) {
        $centralDb->exec('BEGIN IMMEDIATE');
        try {
            $centralVersion = (int) $centralDb->query('PRAGMA user_version')->fetchColumn();
            foreach ($centralMigrations as $v => $step) {
                if ($v > $centralVersion) {
                    $step($centralDb);
                    $centralDb->exec('PRAGMA user_version = ' . (int) $v);
                }
            }
            $centralDb->exec('COMMIT');
        } catch (Throwable $e) {
            $centralDb->exec('ROLLBACK');
            throw $e;
        }
    }
    unset($centralMigrations, $centralVersion);

    // Reset de contraseñas vía variable de entorno (útil para pruebas/deploy nuevo)
    // Configurar en Railway: ADMIN_RESET_PASSWORD=miClaveSegura
    $resetPw = getenv('ADMIN_RESET_PASSWORD');
    if ($resetPw && $resetPw !== '') {
        $hash = password_hash($resetPw, PASSWORD_DEFAULT);
        $stmt = $centralDb->prepare('UPDATE control_clientes SET password_hash = ?, password_plain = ? WHERE codigo IN (?, ?)');
        $stmt->execute([$hash, $resetPw, 'admin', 'kino']);
    }
} catch (PDOException $e) {
    // Si la conexión falla, detener la ejecución con un mensaje claro
    die('❌ Error conectando a la base central: ' . $e->getMessage());
}

// Funciones por cliente: si la página pertenece a una función apagada para el cliente
// con sesión, responde 403 (si la sesión se inicia después, lo hace session_init.php)
require_once BASE_DIR . '/helpers/funciones.php';
if (isset($_SESSION)) {
    kt_guardia_funciones();
}

// MODO LOCAL: paquete instalado en el PC de un cliente (docs/modo_local/).
// El marcador solo lo crea la herramienta de empaquetado; en la nube no existe
// (y aunque alguien lo subiera por error, en Railway se ignora).
if (is_file(BASE_DIR . '/local/MODO_LOCAL') && !getenv('RAILWAY_ENVIRONMENT')) {
    require_once BASE_DIR . '/local/arranque.php';
}