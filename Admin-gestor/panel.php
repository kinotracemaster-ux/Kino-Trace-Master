<?php
/**
 * Panel de Administración - Gestor de Clientes
 *
 * Funcionalidades:
 * - Crear nuevo cliente (con colores personalizados)
 * - Clonar cliente existente (incluyendo datos y archivos)
 * - Importar SQL a cliente
 * - Cambiar contraseña de cliente
 * - Habilitar/Deshabilitar cliente
 * - Eliminar cliente
 */

require_once __DIR__ . '/../helpers/session_init.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers/tenant.php';
require_once __DIR__ . '/../helpers/subdomain.php';
require_once __DIR__ . '/../helpers/mailer.php';
require_once __DIR__ . '/../helpers/alta_cliente.php';
require_once __DIR__ . '/../helpers/api_externa.php';

// Block admin access from client subdomains
$sub = getSubdomain();
if ($sub !== null && $sub !== 'admin') {
    header('HTTP/1.1 403 Forbidden');
    die('<div style="text-align:center; padding:50px; font-family:Arial;">
        <h2>⛔ Acceso Denegado</h2>
        <p>El panel de administración no está disponible desde este subdominio.</p>
        <a href="//kino-trace.com/Admin-gestor/panel.php">Ir al panel admin</a>
    </div>');
}

// Solo con la clave maestra (ADMIN_SECRET → is_admin). Antes también entraba la sesión del
// cliente "kino" o de "admin" con su contraseña de cliente.
if (empty($_SESSION['is_admin'])) {
    header('Location: login.php');
    exit;
}

$message = '';
$error = '';
$apiClaveNueva = null; // clave de API recién creada: se muestra UNA vez

// AJAX: devolver datos de página pública en JSON
if (isset($_GET['get_public_page'])) {
    header('Content-Type: application/json');
    $ppCode = sanitize_code($_GET['get_public_page']);
    $stmt = $centralDb->prepare('SELECT * FROM pagina_publica WHERE codigo = ? LIMIT 1');
    $stmt->execute([$ppCode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode($row ?: new stdClass());
    exit;
}

// AJAX: Enviar enlace de recuperación de contraseña al email del cliente
if (isset($_POST['ajax_action']) && $_POST['ajax_action'] === 'send_reset_email') {
    header('Content-Type: application/json');
    $code = sanitize_code($_POST['client_code'] ?? '');
    if ($code === '') {
        echo json_encode(['success' => false, 'error' => 'Código de cliente inválido.']);
        exit;
    }
    $stmt = $centralDb->prepare('SELECT codigo, nombre, email FROM control_clientes WHERE codigo = ? AND activo = 1 LIMIT 1');
    $stmt->execute([$code]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client || empty($client['email'])) {
        echo json_encode(['success' => false, 'error' => 'El cliente no tiene correo registrado.']);
        exit;
    }
    // Generar token
    $token = bin2hex(random_bytes(32));
    $expiry = date('Y-m-d H:i:s', strtotime('+1 hour'));
    $stmt = $centralDb->prepare('UPDATE control_clientes SET reset_token = ?, reset_token_expiry = ? WHERE codigo = ?');
    $stmt->execute([$token, $expiry, $code]);
    // Link siempre apunta al dominio principal
    $baseDomain = defined('APP_BASE_DOMAIN') ? APP_BASE_DOMAIN : 'kino-trace.com';
    $resetLink = "https://{$baseDomain}/reset_password.php?token={$token}";
    // Enviar correo
    $subject = 'Recuperar contraseña - KINO TRACE';
    $body = "<p>Hola <b>" . htmlspecialchars($client['nombre']) . "</b>,</p>"
        . "<p>Se ha solicitado un cambio de contraseña para su cuenta.</p>"
        . "<p><a href='{$resetLink}' style='background:#3b82f6;color:#fff;padding:12px 24px;border-radius:8px;text-decoration:none;display:inline-block;'>Cambiar Contraseña</a></p>"
        . "<p style='font-size:0.85em;color:#666;'>Este enlace expira en 1 hora. Si no solicitó este cambio, ignore este mensaje.</p>";
    $result = send_mail($client['email'], $subject, $body);
    if ($result === true) {
        echo json_encode(['success' => true, 'message' => "Enlace enviado a {$client['email']}"]);
    } else {
        echo json_encode(['success' => false, 'error' => "Error al enviar: $result"]);
    }
    exit;
}
$createdClientCode = '';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';

        // CREAR NUEVO CLIENTE
        if ($action === 'create') {
            // Alta en UN paso (helpers/alta_cliente.php): valida código, subdominio y que no
            // quede una carpeta vieja, crea todo, deshace si falla y verifica que funcione
            $alta = kt_alta_cliente([
                'codigo' => $_POST['code'] ?? '',
                'nombre' => $_POST['name'] ?? '',
                'password' => $_POST['password'] ?? '',
                'email' => $_POST['email'] ?? '',
                'titulo' => $_POST['titulo'] ?? '',
                'color_primario' => $_POST['color_primario'] ?? '',
                'color_secundario' => $_POST['color_secundario'] ?? '',
                'subdominio' => $_POST['subdominio'] ?? '',
                'funciones' => (array) ($_POST['funciones'] ?? []),
            ]);
            $code = $alta['codigo'];
            $name = trim($_POST['name'] ?? '');
            $copyKinoData = isset($_POST['copy_kino_data']);

            if ($alta['error'] !== null && empty($alta['chequeos'])) {
                $error = $alta['error'];
            } else {
                    $altaResumen = $alta;
                    $extraMsg = '';

                    // Process logo upload
                    if (!empty($_FILES['logo_file']['tmp_name']) && $_FILES['logo_file']['error'] === UPLOAD_ERR_OK) {
                        $logoExt = strtolower(pathinfo($_FILES['logo_file']['name'], PATHINFO_EXTENSION));
                        if (in_array($logoExt, ['png', 'jpg', 'jpeg', 'gif'])) {
                            $logoDir = CLIENTS_DIR . "/{$code}/";
                            $logoPath = $logoDir . 'logo.' . $logoExt;
                            // Remove old logos
                            foreach (['png', 'jpg', 'jpeg', 'gif'] as $ext) {
                                $old = $logoDir . 'logo.' . $ext;
                                if (file_exists($old))
                                    unlink($old);
                            }
                            if (move_uploaded_file($_FILES['logo_file']['tmp_name'], $logoPath)) {
                                $extraMsg .= ' + Logo subido.';
                            }
                        }
                    }

                    // Copy KINO reference data if requested
                    if ($copyKinoData) {
                        try {
                            $kinoDbPath = CLIENTS_DIR . '/kino/kino.db';
                            $newDbPath = CLIENTS_DIR . "/{$code}/{$code}.db";

                            if (!file_exists($kinoDbPath)) {
                                $extraMsg .= " ⚠️ No se encontró la base de datos de KINO en: {$kinoDbPath}";
                            } else {
                                // Estrategia: copiar el archivo .db de kino directamente al nuevo cliente
                                // Esto clona TODOS los datos exactamente (docs, códigos, configuración, etc.)
                                copy($kinoDbPath, $newDbPath);
                                chmod($newDbPath, 0666);

                                // Verificar que se copió correctamente
                                $newDb = new PDO('sqlite:' . $newDbPath);
                                $newDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                                $docCount = (int) $newDb->query("SELECT COUNT(*) FROM documentos")->fetchColumn();
                                $codeCount = (int) $newDb->query("SELECT COUNT(*) FROM codigos")->fetchColumn();

                                $extraMsg .= " + Base de datos KINO clonada ({$docCount} documentos, {$codeCount} códigos).";
                            }
                        } catch (Exception $e) {
                            $extraMsg .= " ⚠️ Error clonando datos de KINO: " . $e->getMessage();
                        }
                    }

                    // Process SQL file if uploaded (MySQL dump → KINO-TRACE SQLite)
                    if (!empty($_FILES['sql_file']['tmp_name']) && $_FILES['sql_file']['error'] === UPLOAD_ERR_OK) {
                        $sqlContent = file_get_contents($_FILES['sql_file']['tmp_name']);
                        $newDb = open_client_db($code);

                        // Parse documents
                        preg_match_all(
                            "/INSERT\s+INTO\s+`?documents`?.*?VALUES\s*(.+?)\s*;/si",
                            $sqlContent,
                            $docMatches
                        );

                        $idMap = [];
                        $docCount = 0;
                        $stmtDoc = $newDb->prepare("INSERT INTO documentos (tipo, numero, fecha, ruta_archivo, original_path) VALUES (?, ?, ?, ?, ?)");

                        foreach ($docMatches[1] as $block) {
                            // Line-by-line regex: handles parentheses inside quoted strings
                            preg_match_all(
                                "/^\s*\((\d+)\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/m",
                                $block,
                                $docRows,
                                PREG_SET_ORDER
                            );
                            foreach ($docRows as $m) {
                                $oldId = (int) $m[1];
                                $docName = stripslashes($m[2]);
                                $docDate = stripslashes($m[3]);
                                $docPath = stripslashes($m[4]);
                                $stmtDoc->execute(['importado_sql', $docName, $docDate, 'pending', $docPath]);
                                $idMap[$oldId] = (int) $newDb->lastInsertId();
                                $docCount++;
                            }
                        }

                        // Parse codes
                        preg_match_all(
                            "/INSERT\s+INTO\s+`?codes`?.*?VALUES\s*(.+?)\s*;/si",
                            $sqlContent,
                            $codeMatches
                        );

                        $codeCount = 0;
                        $stmtCode = $newDb->prepare("INSERT INTO codigos (documento_id, codigo) VALUES (?, ?)");

                        foreach ($codeMatches[1] as $block) {
                            preg_match_all(
                                "/^\s*\(\d+\s*,\s*(\d+)\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/m",
                                $block,
                                $codeRows,
                                PREG_SET_ORDER
                            );
                            foreach ($codeRows as $m) {
                                $oldDocId = (int) $m[1];
                                $codeVal = stripslashes($m[2]);
                                $newDocId = $idMap[$oldDocId] ?? null;
                                if ($newDocId) {
                                    $stmtCode->execute([$newDocId, $codeVal]);
                                    $codeCount++;
                                }
                            }
                        }

                        $extraMsg .= " + SQL importado ({$docCount} docs, {$codeCount} códigos).";
                    }

                    // Process ZIP file if uploaded (link PDFs to documents)
                    if (!empty($_FILES['zip_file']['tmp_name']) && $_FILES['zip_file']['error'] === UPLOAD_ERR_OK) {
                        require_once __DIR__ . '/../helpers/pdf_linker.php';
                        $newDb = $newDb ?? open_client_db($code);

                        // Debug: verify docs exist before linking
                        $pendingCount = $newDb->query("SELECT COUNT(*) FROM documentos WHERE ruta_archivo = 'pending'")->fetchColumn();
                        $totalDocs = $newDb->query("SELECT COUNT(*) FROM documentos")->fetchColumn();

                        $uploadDir = CLIENTS_DIR . "/{$code}/uploads/sql_import/";
                        $zipResult = processZipAndLink($newDb, $_FILES['zip_file']['tmp_name'], $uploadDir, 'sql_import/');
                        $linked = $zipResult['updated'] ?? 0;
                        $created = $zipResult['created'] ?? 0;
                        $dupes = $zipResult['duplicates'] ?? 0;
                        $unmatched = $zipResult['unmatched'] ?? 0;

                        // Check how many still pending after linking
                        $stillPending = $newDb->query("SELECT COUNT(*) FROM documentos WHERE ruta_archivo = 'pending'")->fetchColumn();

                        // Get orphan document names for display
                        $orphanDocs = [];
                        if ($stillPending > 0) {
                            $orphanStmt = $newDb->query("SELECT id, numero, original_path FROM documentos WHERE ruta_archivo = 'pending' ORDER BY numero");
                            $orphanDocs = $orphanStmt->fetchAll(PDO::FETCH_ASSOC);
                        }

                        $extraMsg .= " + ZIP: {$linked} vinculados, {$created} creados, {$dupes} duplicados, {$unmatched} sin procesar.";
                        if ($stillPending > 0) {
                            $extraMsg .= " ⚠️ {$stillPending} documentos sin PDF.";
                        }
                    }

                    $fallidos = array_filter($alta['chequeos'], fn($c) => !$c['ok']);
                    $message = ($fallidos ? "⚠️ Cliente '{$name}' creado, pero revise: "
                        . implode('; ', array_map(fn($c) => $c['que'] . ($c['detalle'] !== '' ? " ({$c['detalle']})" : ''), $fallidos)) . '.'
                        : "✅ Cliente '{$name}' creado y verificado en {$alta['ms']} ms (" . count($alta['chequeos']) . ' chequeos en verde).') . $extraMsg;

                    // Store created client code for batch ZIP UI
                    $createdClientCode = $code;
            }
        }

        // CLONAR CLIENTE
        elseif ($action === 'clone') {
            $source = sanitize_code($_POST['source'] ?? '');
            $newCode = sanitize_code($_POST['new_code'] ?? '');
            $newName = trim($_POST['new_name'] ?? '');
            $newPassword = $_POST['new_password'] ?? '';

            if ($source === '' || $newCode === '' || $newName === '' || $newPassword === '') {
                $error = 'Debe completar todos los campos de clonación.';
            } elseif ($p = kt_subdominio_problema($centralDb, $newCode, $newCode)) {
                $error = $p . ' Use otro código.';
            } else {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                clone_client($source, $newCode, $newName, $hash);
                $message = "✅ Cliente clonado desde '{$source}' a '{$newCode}'.";
            }
        }

        // CAMBIAR CONTRASEÑA
        elseif ($action === 'change_password') {
            $code = sanitize_code($_POST['client_code'] ?? '');
            $newPassword = $_POST['new_password'] ?? '';

            if ($code === '' || $newPassword === '') {
                $error = 'Debe especificar el cliente y la nueva contraseña.';
            } else {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $centralDb->prepare('UPDATE control_clientes SET password_hash = ?, password_plain = ? WHERE codigo = ?');
                $stmt->execute([$hash, $newPassword, $code]);
                $message = "✅ Contraseña actualizada para '{$code}'.";
            }
        }

        // ACTUALIZAR COLORES Y LOGO
        elseif ($action === 'update_colors') {
            $code = sanitize_code($_POST['client_code'] ?? '');
            $titulo = trim($_POST['titulo'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $colorP = trim($_POST['color_primario'] ?? '#3b82f6');
            $colorS = trim($_POST['color_secundario'] ?? '#64748b');

            if ($code !== '') {
                $stmt = $centralDb->prepare('UPDATE control_clientes SET titulo = ?, email = ?, color_primario = ?, color_secundario = ? WHERE codigo = ?');
                $stmt->execute([$titulo, $email, $colorP, $colorS, $code]);

                $logoMsg = '';
                // Handle logo removal
                if (!empty($_POST['remove_logo'])) {
                    $logoDir = CLIENTS_DIR . "/{$code}/";
                    foreach (['png', 'jpg', 'jpeg', 'gif'] as $ext) {
                        $old = $logoDir . 'logo.' . $ext;
                        if (file_exists($old))
                            unlink($old);
                    }
                    $logoMsg = ' + Logo eliminado.';
                }
                // Process logo upload if provided (takes priority over remove)
                elseif (!empty($_FILES['logo_file']['tmp_name']) && $_FILES['logo_file']['error'] === UPLOAD_ERR_OK) {
                    $logoExt = strtolower(pathinfo($_FILES['logo_file']['name'], PATHINFO_EXTENSION));
                    if (in_array($logoExt, ['png', 'jpg', 'jpeg', 'gif'])) {
                        $logoDir = CLIENTS_DIR . "/{$code}/";
                        $logoPath = $logoDir . 'logo.' . $logoExt;
                        // Remove old logos
                        foreach (['png', 'jpg', 'jpeg', 'gif'] as $ext) {
                            $old = $logoDir . 'logo.' . $ext;
                            if (file_exists($old))
                                unlink($old);
                        }
                        if (move_uploaded_file($_FILES['logo_file']['tmp_name'], $logoPath)) {
                            $logoMsg = ' + Logo actualizado.';
                        }
                    }
                }

                $message = "✅ Cliente '{$code}' actualizado." . $logoMsg;
            }
        }

        // IMPORTAR SQL (MySQL dump → KINO-TRACE SQLite)
        elseif ($action === 'import_sql') {
            $code = sanitize_code($_POST['client_code'] ?? '');

            if ($code === '' || empty($_FILES['sql_file']['tmp_name'])) {
                $error = 'Debe seleccionar un cliente y un archivo SQL.';
            } else {
                $sqlContent = file_get_contents($_FILES['sql_file']['tmp_name']);
                $db = open_client_db($code);

                // Parse documents from INSERT INTO `documents`
                // Two-stage: first isolate the VALUES block, then parse rows line-by-line
                preg_match_all(
                    "/INSERT\s+INTO\s+`?documents`?.*?VALUES\s*(.+?)\s*;/si",
                    $sqlContent,
                    $docMatches
                );

                $idMap = []; // old_id => new_id
                $docCount = 0;
                $stmtDoc = $db->prepare("INSERT INTO documentos (tipo, numero, fecha, ruta_archivo, original_path) VALUES (?, ?, ?, ?, ?)");

                foreach ($docMatches[1] as $block) {
                    // Line-by-line regex: handles parentheses inside quoted strings
                    preg_match_all(
                        "/^\s*\((\d+)\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/m",
                        $block,
                        $docRows,
                        PREG_SET_ORDER
                    );

                    foreach ($docRows as $m) {
                        $oldId = (int) $m[1];
                        $name = stripslashes($m[2]);
                        $date = stripslashes($m[3]);
                        $path = stripslashes($m[4]);

                        $stmtDoc->execute(['importado_sql', $name, $date, 'pending', $path]);
                        $idMap[$oldId] = (int) $db->lastInsertId();
                        $docCount++;
                    }
                }

                // Parse codes from INSERT INTO `codes`
                preg_match_all(
                    "/INSERT\s+INTO\s+`?codes`?.*?VALUES\s*(.+?)\s*;/si",
                    $sqlContent,
                    $codeMatches
                );

                $codeCount = 0;
                $stmtCode = $db->prepare("INSERT INTO codigos (documento_id, codigo) VALUES (?, ?)");

                foreach ($codeMatches[1] as $block) {
                    preg_match_all(
                        "/^\s*\(\d+\s*,\s*(\d+)\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/m",
                        $block,
                        $codeRows,
                        PREG_SET_ORDER
                    );

                    foreach ($codeRows as $m) {
                        $oldDocId = (int) $m[1];
                        $codeVal = stripslashes($m[2]);

                        $newDocId = $idMap[$oldDocId] ?? null;
                        if ($newDocId) {
                            $stmtCode->execute([$newDocId, $codeVal]);
                            $codeCount++;
                        }
                    }
                }

                $extraMsg = "";

                // Process ZIP if provided
                if (!empty($_FILES['zip_file']['tmp_name']) && $_FILES['zip_file']['error'] === UPLOAD_ERR_OK) {
                    require_once __DIR__ . '/../helpers/pdf_linker.php';
                    $uploadDir = CLIENTS_DIR . "/{$code}/uploads/sql_import/";
                    processZipAndLink($db, $_FILES['zip_file']['tmp_name'], $uploadDir, 'sql_import/');
                    $extraMsg = " + PDFs del ZIP enlazados.";
                }

                $message = "✅ SQL importado: {$docCount} documentos, {$codeCount} códigos.{$extraMsg}";
            }
        }


        // HABILITAR/DESHABILITAR
        elseif ($action === 'toggle') {
            $toggleCode = sanitize_code($_POST['toggle_code'] ?? '');
            if ($toggleCode !== '' && $toggleCode !== 'admin') {
                $stmt = $centralDb->prepare('SELECT activo FROM control_clientes WHERE codigo = ?');
                $stmt->execute([$toggleCode]);
                $curr = (int) $stmt->fetchColumn();
                $new = $curr ? 0 : 1;
                $update = $centralDb->prepare('UPDATE control_clientes SET activo = ? WHERE codigo = ?');
                $update->execute([$new, $toggleCode]);
                $message = $new ? "✅ Cliente habilitado." : "⏸️ Cliente deshabilitado.";
            }
        }

        // ELIMINAR
        elseif ($action === 'delete') {
            $delCode = sanitize_code($_POST['delete_code'] ?? '');
            if ($delCode !== '' && $delCode !== 'admin') {
                // Borrar registro de control_clientes y pagina_publica
                $delStmt = $centralDb->prepare('DELETE FROM control_clientes WHERE codigo = ?');
                $delStmt->execute([$delCode]);
                $centralDb->prepare('DELETE FROM pagina_publica WHERE codigo = ?')->execute([$delCode]);
                try {
                    $centralDb->prepare('DELETE FROM funciones_cliente WHERE codigo = ?')->execute([$delCode]);
                } catch (Throwable $e) {
                }

                // Eliminar directorio
                $dir = CLIENTS_DIR . DIRECTORY_SEPARATOR . $delCode;
                if (is_dir($dir)) {
                    $it = new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS);
                    $files = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
                    foreach ($files as $file) {
                        if ($file->isDir()) {
                            rmdir($file->getRealPath());
                        } else {
                            unlink($file->getRealPath());
                        }
                    }
                    rmdir($dir);
                }
                $message = "🗑️ Cliente '{$delCode}' eliminado.";
            }
        }

        // ACTUALIZAR LA BASE DE TODOS LOS CLIENTES (mismo proceso que corre al publicar)
        elseif ($action === 'migrate_all') {
            $okN = 0;
            $fallos = [];
            foreach (migrate_all_clients() as $mCode => $r) {
                if ($r['despues'] === null && $r['ok']) {
                    continue; // cliente sin base todavía
                }
                if ($r['ok']) {
                    $okN++;
                } else {
                    $fallos[] = "{$mCode} ({$r['error']})";
                }
            }
            if ($fallos) {
                $error = '❌ Bases con error: ' . implode('; ', $fallos);
            } else {
                $message = "✅ {$okN} bases de clientes al día (versión " . client_schema_version() . ').';
            }
        }

        // DIAGNOSTICAR HUÉRFANOS
        elseif ($action === 'diagnose_orphans') {
            $diagCode = sanitize_code($_POST['diag_code'] ?? '');
            if ($diagCode !== '') {
                $diagDb = open_client_db($diagCode);
                $totalDocs = (int) $diagDb->query("SELECT COUNT(*) FROM documentos")->fetchColumn();
                $orphanStmt = $diagDb->query(
                    "SELECT d.id, d.numero, d.tipo, d.original_path,
                            (SELECT COUNT(*) FROM codigos c WHERE c.documento_id = d.id) AS num_codes
                     FROM documentos d
                     WHERE d.ruta_archivo = 'pending' OR d.ruta_archivo IS NULL OR d.ruta_archivo = ''
                     ORDER BY d.numero"
                );
                $orphanDocs = $orphanStmt->fetchAll(PDO::FETCH_ASSOC);
                // Enlazados a un PDF que ya no está en el servidor
                require_once __DIR__ . '/../helpers/pdf_linker.php';
                $brokenDocs = kt_linker_rotos($diagDb, $diagCode);
                $withPdf = $totalDocs - count($orphanDocs) - count($brokenDocs);
                $message = "🔍 Diagnóstico de '{$diagCode}': {$totalDocs} documentos totales, {$withPdf} con PDF, " . (count($orphanDocs) + count($brokenDocs)) . " sin PDF.";
                // Store for JSON response
                $diagOrphanData = [
                    'client_code' => $diagCode,
                    'total_docs' => $totalDocs,
                    'with_pdf' => $withPdf,
                    'orphan_count' => count($orphanDocs),
                    'orphan_docs' => $orphanDocs,
                    'broken_count' => count($brokenDocs),
                    'broken_docs' => $brokenDocs
                ];
            }
        }

        // RE-ENLAZAR HUÉRFANOS CON LOS PDF QUE YA ESTÁN EN EL SERVIDOR (sin subir nada)
        elseif ($action === 'relink_server') {
            $diagCode = sanitize_code($_POST['diag_code'] ?? '');
            $aplicar = ($_POST['aplicar'] ?? '') === '1';
            if ($diagCode === '' || !is_dir(CLIENTS_DIR . "/{$diagCode}")) {
                $error = 'Cliente no válido.';
            } else {
                require_once __DIR__ . '/../helpers/pdf_linker.php';
                $relDb = open_client_db($diagCode);
                $respaldo = null;
                if ($aplicar) {
                    // Respaldo de la base antes de tocarla (se puede restaurar desde 💻 Modo local)
                    require_once __DIR__ . '/../helpers/sync_local.php';
                    $respaldo = basename(kt_respaldar_cliente(CLIENTS_DIR, $diagCode, 'antes_reenlazar'));
                }
                $rotos = array_column(kt_linker_rotos($relDb, $diagCode), 'id');
                $relinkData = relinkFromServer($relDb, CLIENTS_DIR . "/{$diagCode}/uploads", $aplicar, $rotos);
                $relinkData['respaldo'] = $respaldo;
                $message = ($aplicar ? '✅ Re-enlazados ' : '🔎 Se pueden re-enlazar ') . count($relinkData['enlaces'])
                    . ' documento(s) con PDF que ya están en el servidor. Sin PDF en el servidor: ' . count($relinkData['sin_archivo']) . '.';
            }
        }

        // GUARDAR PÁGINA PÚBLICA
        elseif ($action === 'update_public_page') {
            $code = sanitize_code($_POST['pp_code'] ?? '');
            if ($code !== '') {
                $stmt = $centralDb->prepare(
                    "INSERT INTO pagina_publica (codigo, intro_titulo, intro_texto, instrucciones, footer_texto, footer_ubicacion, footer_telefono, footer_url, aviso_legal)
                     VALUES (:c, :it, :ix, :ins, :ft, :fu, :ftel, :furl, :al)
                     ON CONFLICT(codigo) DO UPDATE SET
                       intro_titulo=:it, intro_texto=:ix, instrucciones=:ins,
                       footer_texto=:ft, footer_ubicacion=:fu, footer_telefono=:ftel,
                       footer_url=:furl, aviso_legal=:al"
                );
                $stmt->execute([
                    ':c' => $code,
                    ':it' => $_POST['pp_intro_titulo'] ?? '',
                    ':ix' => $_POST['pp_intro_texto'] ?? '',
                    ':ins' => $_POST['pp_instrucciones'] ?? '',
                    ':ft' => $_POST['pp_footer_texto'] ?? '',
                    ':fu' => $_POST['pp_footer_ubicacion'] ?? '',
                    ':ftel' => $_POST['pp_footer_telefono'] ?? '',
                    ':furl' => $_POST['pp_footer_url'] ?? '',
                    ':al' => $_POST['pp_aviso_legal'] ?? '',
                ]);
                $message = "✅ Página pública de '{$code}' actualizada.";
            }
        }

        // FUNCIONES DEL CLIENTE (prender / apagar)
        elseif ($action === 'update_funciones') {
            $code = sanitize_code($_POST['fn_code'] ?? '');
            if ($code !== '' && $code !== 'admin') {
                kt_funciones_guardar($centralDb, $code, array_map('strval', (array) ($_POST['funciones'] ?? [])));
                $apagadas = array_keys(array_filter(kt_funciones_cliente($code), fn($on) => !$on));
                $message = "✅ Funciones de '{$code}': " . ($apagadas
                    ? 'apagadas ' . implode(', ', array_map(fn($f) => KT_FUNCIONES[$f]['nombre'], $apagadas)) . '.'
                    : 'todas activas.');
            }
        }

        // API EXTERNA: crear / revocar claves (helpers/api_externa.php)
        elseif ($action === 'api_crear_clave') {
            $code = sanitize_code($_POST['api_code'] ?? '');
            $st = $centralDb->prepare('SELECT COUNT(*) FROM control_clientes WHERE codigo = ?');
            $st->execute([$code]);
            if ($code === '' || $code === 'admin' || !$st->fetchColumn()) {
                $error = 'Cliente no válido para crear la clave.';
            } else {
                $apiClaveNueva = ['codigo' => $code, 'clave' => kt_api_crear_clave($centralDb, $code, (string) ($_POST['api_etiqueta'] ?? ''))];
                $message = "✅ Clave de API creada para '{$code}'.";
            }
        } elseif ($action === 'api_revocar_clave') {
            $code = sanitize_code($_POST['api_code'] ?? '');
            $message = kt_api_revocar_clave($centralDb, (int) ($_POST['api_id'] ?? 0), $code)
                ? "✅ Clave de API revocada para '{$code}'."
                : 'Esa clave no existe o ya estaba revocada.';
        }

        // VERIFICAR QUE UN CLIENTE FUNCIONE
        elseif ($action === 'verify_client') {
            $code = sanitize_code($_POST['verify_code'] ?? '');
            if ($code !== '') {
                $chequeos = kt_verificar_cliente($code);
                $malos = array_filter($chequeos, fn($c) => !$c['ok']);
                $texto = implode(' · ', array_map(fn($c) => ($c['ok'] ? '✓ ' : '✗ ') . $c['que'] . ($c['detalle'] !== '' ? " ({$c['detalle']})" : ''), $chequeos));
                if ($malos) {
                    $error = "Cliente '{$code}' con problemas: " . $texto;
                } else {
                    $message = "✅ Cliente '{$code}' funciona: " . $texto;
                }
            }
        }

        // ACTUALIZAR SUBDOMINIO
        elseif ($action === 'update_subdomain') {
            $code = sanitize_code($_POST['sub_code'] ?? '');
            $newSub = strtolower(trim($_POST['subdominio'] ?? ''));
            // Sanitize: only allow alphanumeric and hyphens
            $newSub = kt_subdominio_limpio($newSub);
            if ($code !== '' && $code !== 'admin' && $newSub !== '' && ($p = kt_subdominio_problema($centralDb, $newSub, $code))) {
                // Antes no se revisaba: un subdominio igual al de otro cliente (o a su código)
                // hacía que esa dirección abriera el cliente equivocado
                $error = $p;
            } elseif ($code !== '' && $code !== 'admin') {
                $antes = $centralDb->prepare('SELECT subdominio FROM control_clientes WHERE codigo = ?');
                $antes->execute([$code]);
                $subAntes = (string) ($antes->fetchColumn() ?: $code);
                $stmt = $centralDb->prepare('UPDATE control_clientes SET subdominio = ? WHERE codigo = ?');
                $stmt->execute([$newSub ?: null, $code]);
                $subLabel = $newSub ?: $code;
                $message = "✅ Enlace de '{$code}' actualizado a '{$subLabel}." . APP_BASE_DOMAIN . "'.";
                if ($subAntes !== $subLabel && $subAntes !== $code) {
                    // El código siempre abre al cliente (resolveClientCode); un subdominio propio viejo no
                    $message .= " El enlace anterior '{$subAntes}." . APP_BASE_DOMAIN . "' ya no abre este cliente: avísale.";
                }
            }
        }
    }
} catch (Exception $ex) {
    $error = '❌ Error: ' . $ex->getMessage();
}

// Si es petición AJAX, devolver JSON y salir
if (
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
    && $_SERVER['REQUEST_METHOD'] === 'POST' && ($action ?? '') !== '' && ($action ?? '') !== 'send_reset_email'
) {
    header('Content-Type: application/json');
    if ($error) {
        echo json_encode(['success' => false, 'error' => $error]);
    } else {
        $jsonResp = ['success' => true, 'message' => $message ?: '✅ Operación completada.', 'createdCode' => $createdClientCode];
        // Include orphan diagnostics data if available
        if (!empty($diagOrphanData)) {
            $jsonResp['orphan_data'] = $diagOrphanData;
        }
        if (!empty($relinkData)) {
            $jsonResp['relink_data'] = $relinkData;
        }
        echo json_encode($jsonResp);
    }
    exit;
}

// Obtener lista de clientes con detalles
$clients = $centralDb->query("
    SELECT codigo, nombre, titulo, email, color_primario, color_secundario, activo, fecha_creacion, subdominio, password_plain 
    FROM control_clientes 
    ORDER BY nombre
")->fetchAll(PDO::FETCH_ASSOC);

// Para clonación
$clientCodes = array_column($clients, 'codigo');

// SEGURIDAD (aislamiento entre clientes): resumen para detectar datos/marca cruzados.
// - Documentos en la base PROPIA de cada cliente (abierta solo lectura, sin crearla).
// - Mismo título (marca) que otro cliente: el panel del cliente mostraría otra empresa.
// - Bases .db de OTROS clientes dentro de su carpeta (restos de una clonación antigua).
$titleOwners = [];
foreach ($clients as $cli) {
    $t = mb_strtolower(trim((string) ($cli['titulo'] ?? '')));
    if ($t !== '') {
        $titleOwners[$t][] = $cli['codigo'];
    }
}
$clientHealth = [];
foreach ($clients as $cli) {
    $code = $cli['codigo'];
    $h = ['docs' => null, 'same_title' => [], 'foreign_db' => [], 'schema' => client_schema_version_of($code)];
    $dbFile = client_db_path($code);
    if (is_file($dbFile)) {
        try {
            $ro = new PDO('sqlite:' . $dbFile, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $h['docs'] = (int) $ro->query('SELECT COUNT(*) FROM documentos')->fetchColumn();
            // Códigos basura que guardaba la subida masiva (ZIP) hasta nov. 2026: "1", "Array"
            // y el aviso "No se pudo extraer texto..." (va por el índice de códigos, es rápido)
            $h['basura'] = (int) $ro->query("SELECT COUNT(*) FROM codigos WHERE codigo IN ('', '1', 'Array')
                OR (codigo >= 'No se pudo extraer' AND codigo < 'No se pudo extraes')")->fetchColumn();
            // Lo más buscado en los últimos 30 días sin encontrar nada (helpers/busquedas_sin_resultado.php)
            $h['sin_resultado'] = kt_busquedas_sin_resultado_top($ro, 30, 8);
        } catch (Throwable $e) {
            $h['docs'] = null;
        }
        $ro = null;
    }
    $t = mb_strtolower(trim((string) ($cli['titulo'] ?? '')));
    if ($t !== '' && count($titleOwners[$t] ?? []) > 1) {
        $h['same_title'] = array_values(array_diff($titleOwners[$t], [$code]));
    }
    foreach (glob(CLIENTS_DIR . DIRECTORY_SEPARATOR . $code . DIRECTORY_SEPARATOR . '*.db') ?: [] as $f) {
        if (basename($f) !== $code . '.db') {
            $h['foreign_db'][] = basename($f);
        }
    }
    $clientHealth[$code] = $h;
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestor de Clientes - Admin</title>
    <link rel="stylesheet" href="../assets/css/styles.css">
    <style>
        /* ═══════ MODAL DE PROGRESO ═══════ */
        .progress-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(0, 0, 0, 0.6);
            backdrop-filter: blur(4px);
            justify-content: center;
            align-items: center;
        }

        .progress-overlay.active {
            display: flex;
        }

        .progress-box {
            background: var(--bg-secondary, #1e293b);
            border-radius: 16px;
            padding: 2rem 2.5rem;
            min-width: 360px;
            max-width: 480px;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.5);
            text-align: center;
            animation: progressIn 0.3s ease;
        }

        @keyframes progressIn {
            from {
                transform: scale(0.9) translateY(20px);
                opacity: 0;
            }

            to {
                transform: scale(1) translateY(0);
                opacity: 1;
            }
        }

        .progress-spinner {
            width: 48px;
            height: 48px;
            border: 4px solid rgba(255, 255, 255, 0.15);
            border-top-color: var(--accent-primary, #3b82f6);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
            margin: 0 auto 1rem;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        .progress-title {
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 0.75rem;
        }

        .progress-steps {
            font-size: 0.85rem;
            color: var(--text-muted, #94a3b8);
            min-height: 24px;
            margin-bottom: 1rem;
        }

        .progress-bar-track {
            width: 100%;
            height: 6px;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 3px;
            overflow: hidden;
            margin-bottom: 1rem;
        }

        .progress-bar-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--accent-primary, #3b82f6), #818cf8);
            border-radius: 3px;
            width: 0%;
            transition: width 0.5s ease;
        }

        .progress-result {
            font-size: 0.95rem;
            margin-top: 0.5rem;
            padding: 0.75rem;
            border-radius: 8px;
        }

        .progress-result.success {
            background: rgba(34, 197, 94, 0.15);
            color: #4ade80;
        }

        .progress-result.error {
            background: rgba(239, 68, 68, 0.15);
            color: #f87171;
        }

        .progress-close {
            margin-top: 1rem;
            padding: 0.5rem 2rem;
            border-radius: 8px;
            background: var(--accent-primary, #3b82f6);
            color: #fff;
            border: none;
            cursor: pointer;
            font-size: 0.9rem;
            font-weight: 500;
        }

        .progress-close:hover {
            filter: brightness(1.15);
        }

        .admin-layout {
            min-height: 100vh;
            background: var(--bg-primary);
        }

        .admin-header {
            background: var(--bg-secondary);
            border-bottom: 1px solid var(--border-color);
            padding: 1rem 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .admin-header h1 {
            font-size: 1.25rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .admin-header h1 span {
            background: var(--accent-primary);
            color: white;
            padding: 0.25rem 0.5rem;
            border-radius: var(--radius-sm);
            font-size: 0.75rem;
        }

        .admin-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }

        .alert {
            padding: 1rem;
            border-radius: var(--radius-md);
            margin-bottom: 1.5rem;
        }

        .alert-success {
            background: rgba(16, 185, 129, 0.1);
            border: 1px solid rgba(16, 185, 129, 0.2);
            color: var(--accent-success);
        }

        .alert-error {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.2);
            color: #b91c1c;
        }

        .alert-error a {
            color: inherit;
            text-decoration: underline;
            font-weight: 600;
        }

        .clients-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 1rem;
            margin-bottom: 2rem;
        }

        .client-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 1.25rem;
            position: relative;
            overflow: hidden;
        }

        .client-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--client-color, var(--accent-primary));
        }

        .client-card.inactive {
            opacity: 0.6;
        }

        .client-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 0.75rem;
        }

        .client-name {
            font-weight: 600;
            font-size: 1rem;
        }

        .client-code {
            font-size: 0.75rem;
            color: var(--text-muted);
            font-family: var(--font-mono);
        }

        .client-status {
            font-size: 0.75rem;
            padding: 0.25rem 0.5rem;
            border-radius: var(--radius-sm);
        }

        .client-status.active {
            background: rgba(16, 185, 129, 0.1);
            color: var(--accent-success);
        }

        .client-status.inactive {
            background: rgba(239, 68, 68, 0.1);
            color: var(--accent-danger);
        }

        .client-meta {
            font-size: 0.75rem;
            color: var(--text-secondary);
            margin-bottom: 1rem;
        }

        .client-colors {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 1rem;
        }

        .color-swatch {
            width: 24px;
            height: 24px;
            border-radius: 50%;
            border: 2px solid var(--border-color);
        }

        .client-actions {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        .client-actions form {
            display: inline;
        }

        .btn-xs {
            padding: 0.375rem 0.625rem;
            font-size: 0.75rem;
        }

        .btn-danger {
            background: var(--accent-danger);
            color: white;
        }

        .cards-section {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
            gap: 1.5rem;
        }

        .form-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 1.5rem;
        }

        .form-card h3 {
            font-size: 1rem;
            font-weight: 600;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.75rem;
        }

        .form-row.full {
            grid-template-columns: 1fr;
        }

        .color-row {
            display: flex;
            gap: 1rem;
            align-items: center;
        }

        .color-row input[type="color"] {
            width: 50px;
            height: 36px;
            border: 1px solid var(--border-color);
            border-radius: var(--radius-sm);
            cursor: pointer;
        }

        .color-row label {
            font-size: 0.75rem;
            color: var(--text-secondary);
        }

        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal {
            background: var(--bg-secondary);
            border-radius: var(--radius-lg);
            padding: 1.5rem;
            max-width: 450px;
            width: 90%;
        }

        .modal h3 {
            margin-bottom: 1rem;
        }

        /* ═══════ CELULAR: que nada se salga de la pantalla ═══════ */
        @media (max-width: 768px) {
            .admin-header {
                flex-wrap: wrap;
                gap: 0.75rem;
                padding: 0.75rem 1rem;
            }

            .admin-header > .flex {
                flex-wrap: wrap;
                gap: 0.5rem;
            }

            .admin-container {
                padding: 1rem;
            }

            .clients-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            /* Botones cómodos para el dedo (mínimo ~40px de alto) */
            .btn {
                min-height: 40px;
            }

            /* iPhone hace zoom al tocar una casilla con letra menor a 16px */
            input:not([type=checkbox]):not([type=radio]),
            select,
            textarea {
                font-size: 16px !important;
            }
        }
    </style>
</head>

<body>
    <div class="admin-layout">
        <header class="admin-header">
            <h1>
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"
                    stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                </svg>
                Gestor de Clientes <span>ADMIN</span>
            </h1>
            <div class="flex gap-3">
                <a href="../modules/trazabilidad/dashboard.php" class="btn btn-secondary">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24"
                        stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                    </svg>
                    Dashboard
                </a>
                <a href="respaldos.php" class="btn btn-secondary" title="Respaldos automáticos y restaurar un cliente">🛟 Respaldos</a>
                <a href="sync_local.php" class="btn btn-secondary" title="Copias de trabajo en PC y sincronización">💻 Modo local</a>
                <form method="post" style="display:inline" onsubmit="return confirm('¿Actualizar la base de datos de TODOS los clientes a la última versión? Es seguro: solo agrega lo que falte.');">
                    <input type="hidden" name="action" value="migrate_all">
                    <button type="submit" class="btn btn-secondary" title="Pone al día la base de cada cliente (también ocurre solo al publicar)">🗄️ Actualizar bases</button>
                </form>
                <a href="../logout.php" class="btn btn-secondary">Salir</a>
            </div>
        </header>

        <div class="admin-container">
            <?php
            require_once __DIR__ . '/../helpers/respaldo.php';
            foreach (kt_resp_alertas(CLIENTS_DIR) as $al): ?>
                <div class="alert alert-error" role="alert">🛟 <?= htmlspecialchars($al['texto']) ?>
                    <a href="respaldos.php">Ver respaldos</a></div>
            <?php endforeach; ?>
            <?php if ($message): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
                <?php if (!empty($orphanDocs)): ?>
                    <div
                        style="background: rgba(251, 191, 36, 0.1); border: 1px solid rgba(251, 191, 36, 0.3); border-radius: 12px; padding: 1.25rem; margin-bottom: 1.5rem;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                            <h3
                                style="margin: 0; font-size: 1rem; color: #fbbf24; display: flex; align-items: center; gap: 0.5rem;">
                                ⚠️ <?= count($orphanDocs) ?> documentos sin PDF vinculado
                            </h3>
                            <span
                                style="font-size: 0.75rem; color: var(--text-muted); background: rgba(255,255,255,0.05); padding: 0.25rem 0.75rem; border-radius: 20px;">Creación
                                de cliente</span>
                        </div>
                        <div
                            style="max-height: 500px; overflow-y: auto; border-radius: 8px; border: 1px solid var(--border-color);">
                            <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
                                <thead>
                                    <tr style="background: rgba(251, 191, 36, 0.15); position: sticky; top: 0; z-index: 1;">
                                        <th
                                            style="padding: 8px 12px; text-align: left; border-bottom: 1px solid rgba(251, 191, 36, 0.2); font-weight: 600; color: #fbbf24;">
                                            ID</th>
                                        <th
                                            style="padding: 8px 12px; text-align: left; border-bottom: 1px solid rgba(251, 191, 36, 0.2); font-weight: 600; color: #fbbf24;">
                                            Nombre</th>
                                        <th
                                            style="padding: 8px 12px; text-align: left; border-bottom: 1px solid rgba(251, 191, 36, 0.2); font-weight: 600; color: #fbbf24;">
                                            Archivo esperado</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($orphanDocs as $orphan): ?>
                                        <tr style="border-bottom: 1px solid var(--border-color); transition: background 0.15s;"
                                            onmouseover="this.style.background='rgba(255,255,255,0.03)'"
                                            onmouseout="this.style.background='transparent'">
                                            <td
                                                style="padding: 8px 12px; color: var(--text-muted); font-family: var(--font-mono); font-size: 0.8rem;">
                                                <?= $orphan['id'] ?>
                                            </td>
                                            <td style="padding: 8px 12px; font-weight: 500;">
                                                <?= htmlspecialchars($orphan['numero']) ?>
                                            </td>
                                            <td
                                                style="padding: 8px 12px; font-family: var(--font-mono); font-size: 0.8rem; color: var(--text-secondary);">
                                                <?= htmlspecialchars($orphan['original_path'] ?? '') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($apiClaveNueva): ?>
                <div class="alert alert-success" role="status">
                    <strong>Clave de API de '<?= htmlspecialchars($apiClaveNueva['codigo']) ?>'. Cópiela ahora: no se vuelve a mostrar.</strong>
                    <div style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center;margin-top:0.5rem;">
                        <input type="text" id="apiClaveNueva" readonly aria-label="Clave de API nueva" value="<?= htmlspecialchars($apiClaveNueva['clave']) ?>"
                            style="flex:1 1 260px;min-height:44px;font-family:monospace;font-size:16px;padding:0 0.5rem;" onclick="this.select()">
                        <button type="button" class="btn btn-secondary" style="min-height:44px;" onclick="copiarClaveApi(this)">Copiar</button>
                    </div>
                </div>
                <script>
                    function copiarClaveApi(btn) {
                        var i = document.getElementById('apiClaveNueva');
                        i.select();
                        (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
                        btn.textContent = 'Copiada';
                    }
                </script>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <!-- Clients List -->
            <h2 style="margin-bottom: 1rem;">Clientes Registrados (<?= count($clients) ?>)</h2>

            <div class="clients-grid">
                <?php foreach ($clients as $cli): ?>
                    <div class="client-card <?= $cli['activo'] ? '' : 'inactive' ?>"
                        style="--client-color: <?= htmlspecialchars($cli['color_primario'] ?: '#3b82f6') ?>">
                        <div class="client-header">
                            <div>
                                <div class="client-name"><?= htmlspecialchars($cli['nombre']) ?></div>
                                <div class="client-code"><?= htmlspecialchars($cli['codigo']) ?></div>
                            </div>
                            <span class="client-status <?= $cli['activo'] ? 'active' : 'inactive' ?>">
                                <?= $cli['activo'] ? 'Activo' : 'Inactivo' ?>
                            </span>
                        </div>

                        <?php if ($cli['titulo']): ?>
                            <div class="client-meta">📍 <?= htmlspecialchars($cli['titulo']) ?></div>
                        <?php endif; ?>
                        <?php $hl = $clientHealth[$cli['codigo']] ?? null; ?>
                        <?php if ($hl): ?>
                            <div class="client-meta">📄 <?= $hl['docs'] === null ? 'sin base' : number_format($hl['docs']) . ' documentos' ?></div>
                            <?php if (!empty($hl['basura'])): ?>
                                <div class="client-meta" style="color:#b45309;font-weight:600;">⚠️ <?= number_format($hl['basura']) ?> códigos basura de la subida masiva (ZIP) antigua</div>
                            <?php endif; ?>
                            <?php if (!empty($hl['sin_resultado'])): ?>
                                <details class="client-meta">
                                    <summary style="cursor:pointer;">🔎 <?= count($hl['sin_resultado']) ?> búsquedas sin resultado (30 días)</summary>
                                    <?php foreach ($hl['sin_resultado'] as $b): ?>
                                        <div style="font-size:0.8rem;"><b><?= htmlspecialchars($b['codigo']) ?></b>
                                            ×<?= (int) $b['veces'] ?> · <?= htmlspecialchars($b['origen']) ?> · <?= htmlspecialchars(substr($b['ultima'], 0, 10)) ?></div>
                                    <?php endforeach; ?>
                                </details>
                            <?php endif; ?>
                            <?php if ($hl['schema'] !== null && $hl['schema'] < client_schema_version()): ?>
                                <div class="client-meta" style="color:#b45309;font-weight:600;">⚠️ Base desactualizada (v<?= (int) $hl['schema'] ?> de v<?= client_schema_version() ?>): se actualiza sola al entrar, o con «🗄️ Actualizar bases»</div>
                            <?php endif; ?>
                            <?php if ($hl['same_title']): ?>
                                <div class="client-meta" style="color:#b91c1c;font-weight:600;">⚠️ Mismo título que: <?= htmlspecialchars(implode(', ', $hl['same_title'])) ?> (corregir con el botón Editar)</div>
                            <?php endif; ?>
                            <?php if ($hl['foreign_db']): ?>
                                <div class="client-meta" style="color:#b91c1c;font-weight:600;">⚠️ Su carpeta tiene la base de otro cliente: <?= htmlspecialchars(implode(', ', $hl['foreign_db'])) ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!empty($cli['email'])): ?>
                            <div class="client-meta">📧 <?= htmlspecialchars($cli['email']) ?></div>
                        <?php endif; ?>
                        <?php if ($cli['codigo'] !== 'admin'): ?>
                            <?php $subLabel = $cli['subdominio'] ?: $cli['codigo']; ?>
                            <div class="client-meta">🔐 Entrar: <a href="https://<?= htmlspecialchars($subLabel . '.' . APP_BASE_DOMAIN) ?>/"
                                    target="_blank"
                                    style="color: var(--accent-primary); text-decoration: none;"><?= htmlspecialchars($subLabel . '.' . APP_BASE_DOMAIN) ?></a>
                            </div>
                            <div class="client-meta">🔎 Buscador público: <a href="https://<?= htmlspecialchars($subLabel . '.' . APP_BASE_DOMAIN) ?>/modules/Buscador/"
                                    target="_blank"
                                    style="color: var(--accent-primary); text-decoration: none;"><?= htmlspecialchars($subLabel . '.' . APP_BASE_DOMAIN) ?>/modules/Buscador/</a>
                            </div>
                        <?php endif; ?>

                        <div class="client-meta" style="display: flex; align-items: center; gap: 0.5rem;">
                            🔑 <code id="pw_<?= htmlspecialchars($cli['codigo']) ?>"
                                style="letter-spacing: 1px;"><?= str_repeat('•', 6) ?></code>
                            <button type="button" class="btn btn-secondary"
                                style="padding: 2px 6px; font-size: 0.65rem; line-height: 1;"
                                onclick="togglePw('<?= htmlspecialchars($cli['codigo']) ?>', '<?= htmlspecialchars($cli['password_plain'] ?? '') ?>')">
                                👁️
                            </button>
                        </div>

                        <div class="client-colors">
                            <div class="color-swatch"
                                style="background: <?= htmlspecialchars($cli['color_primario'] ?: '#3b82f6') ?>"
                                title="Primario"></div>
                            <div class="color-swatch"
                                style="background: <?= htmlspecialchars($cli['color_secundario'] ?: '#64748b') ?>"
                                title="Secundario"></div>
                        </div>

                        <div class="client-actions">
                            <button class="btn btn-secondary btn-xs"
                                onclick="openEditModal('<?= htmlspecialchars($cli['codigo']) ?>', '<?= htmlspecialchars($cli['titulo']) ?>', '<?= htmlspecialchars($cli['email'] ?? '') ?>', '<?= htmlspecialchars($cli['color_primario']) ?>', '<?= htmlspecialchars($cli['color_secundario']) ?>')">
                                Editar
                            </button>
                            <button class="btn btn-secondary btn-xs"
                                onclick="openPasswordModal('<?= htmlspecialchars($cli['codigo']) ?>', '<?= htmlspecialchars($cli['password_plain'] ?? '') ?>')">
                                🔑 Clave
                            </button>
                            <?php if (!empty($cli['email'])): ?>
                                <button class="btn btn-secondary btn-xs" id="resetBtn_<?= htmlspecialchars($cli['codigo']) ?>"
                                    onclick="sendResetEmail('<?= htmlspecialchars($cli['codigo']) ?>')">
                                    📧 Enviar Clave
                                </button>
                            <?php endif; ?>
                            <?php if ($cli['codigo'] !== 'admin'): ?>
                                <button class="btn btn-secondary btn-xs" title="Ver, copiar y editar los enlaces para entrar"
                                    onclick="openSubdomainModal('<?= htmlspecialchars($cli['codigo']) ?>', '<?= htmlspecialchars($cli['subdominio'] ?? '') ?>')">
                                    🔗 Enlaces
                                </button>
                                <button class="btn btn-secondary btn-xs" title="Editar página pública"
                                    onclick="openPublicPageModal('<?= htmlspecialchars($cli['codigo']) ?>')">
                                    🌐 Pág. Pública
                                </button>
                                <form method="post">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="toggle_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                    <button type="submit" class="btn btn-secondary btn-xs">
                                        <?= $cli['activo'] ? 'Pause' : 'Activar' ?>
                                    </button>
                                </form>
                                <form method="post">
                                    <input type="hidden" name="action" value="verify_client">
                                    <input type="hidden" name="verify_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                    <button type="submit" class="btn btn-secondary btn-xs" title="Revisa base, carpeta, subdominio, marca y funciones">✓ Verificar</button>
                                </form>
                                <button class="btn btn-secondary btn-xs" title="Ver documentos sin PDF"
                                    onclick="diagnoseOrphans('<?= htmlspecialchars($cli['codigo']) ?>', '<?= htmlspecialchars($cli['nombre']) ?>')">
                                    🔍 Huérfanos
                                </button>
                                <form method="post"
                                    onsubmit="return confirmDeleteClient('<?= htmlspecialchars($cli['codigo']) ?>');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="delete_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                    <button type="submit" class="btn btn-danger btn-xs">Eliminar</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <?php if ($cli['codigo'] !== 'admin'): ?>
                            <?php $fnCli = kt_funciones_cliente($cli['codigo']); $fnOff = array_keys(array_filter($fnCli, fn($on) => !$on)); ?>
                            <details style="margin-top:0.5rem;">
                                <summary class="client-meta" style="cursor:pointer;">⚙️ Funciones<?= $fnOff ? ' — ' . count($fnOff) . ' apagada(s)' : ': todas activas' ?></summary>
                                <form method="post" style="margin-top:0.4rem;">
                                    <input type="hidden" name="action" value="update_funciones">
                                    <input type="hidden" name="fn_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                    <?php foreach (KT_FUNCIONES as $fk => $fd): ?>
                                        <label class="client-meta" style="display:flex;gap:0.4rem;align-items:flex-start;" title="<?= htmlspecialchars($fd['detalle']) ?>">
                                            <input type="checkbox" name="funciones[]" value="<?= $fk ?>" <?= $fnCli[$fk] ? 'checked' : '' ?>>
                                            <span><?= htmlspecialchars($fd['nombre']) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                    <button type="submit" class="btn btn-secondary btn-xs" style="margin-top:0.3rem;">Guardar funciones</button>
                                </form>
                            </details>
                            <?php $apiKs = kt_api_listar_claves($centralDb, $cli['codigo']); $apiAct = count(array_filter($apiKs, fn($k) => $k['activa'])); ?>
                            <details style="margin-top:0.5rem;">
                                <summary class="client-meta" style="cursor:pointer;min-height:44px;display:flex;align-items:center;">🔑 API: <?= $apiAct ?> clave(s) activa(s)</summary>
                                <?php foreach ($apiKs as $k): ?>
                                    <div class="client-meta" style="display:flex;flex-wrap:wrap;gap:0.4rem;align-items:center;margin:0.3rem 0;">
                                        <span style="flex:1 1 200px;<?= $k['activa'] ? '' : 'text-decoration:line-through;' ?>">
                                            <?= htmlspecialchars($k['etiqueta'] !== '' ? $k['etiqueta'] : '(sin etiqueta)') ?>
                                            · creada <?= htmlspecialchars(substr($k['creada'], 0, 10)) ?>
                                            · último uso <?= htmlspecialchars($k['ultimo_uso'] ? substr($k['ultimo_uso'], 0, 16) : 'nunca') ?>
                                            <?= $k['activa'] ? '' : '· revocada' ?>
                                        </span>
                                        <?php if ($k['activa']): ?>
                                            <form method="post" data-sin-ajax="1" onsubmit="return confirm('¿Revocar esta clave? La otra aplicación dejará de funcionar con ella.');">
                                                <input type="hidden" name="action" value="api_revocar_clave">
                                                <input type="hidden" name="api_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                                <input type="hidden" name="api_id" value="<?= (int) $k['id'] ?>">
                                                <button type="submit" class="btn btn-danger btn-xs" style="min-height:44px;">Revocar</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <form method="post" data-sin-ajax="1" style="margin-top:0.4rem;display:flex;flex-wrap:wrap;gap:0.4rem;align-items:center;">
                                    <input type="hidden" name="action" value="api_crear_clave">
                                    <input type="hidden" name="api_code" value="<?= htmlspecialchars($cli['codigo']) ?>">
                                    <label for="apiEt_<?= htmlspecialchars($cli['codigo']) ?>" class="client-meta">Etiqueta</label>
                                    <input type="text" id="apiEt_<?= htmlspecialchars($cli['codigo']) ?>" name="api_etiqueta" maxlength="80" placeholder="p. ej. Visor Kino"
                                        style="flex:1 1 160px;min-height:44px;font-size:16px;padding:0 0.5rem;">
                                    <button type="submit" class="btn btn-secondary btn-xs" style="min-height:44px;">Crear clave</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php $lentas = kt_lento_resumen(7); ?>
            <details class="form-card" style="margin:1.5rem 0;" <?= $lentas ? '' : 'hidden' ?>>
                <summary style="cursor:pointer;font-weight:700;">🐢 Páginas lentas, últimos 7 días (<?= count($lentas) ?>)</summary>
                <p class="client-meta" style="margin:0.5rem 0;">Páginas que tardaron más de <?= number_format(kt_lento_umbral_ms()) ?> ms. Las de arriba son las que más tiempo le quitan a los clientes.</p>
                <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;font-size:0.85rem;">
                        <thead><tr style="text-align:left;"><th>Página</th><th>Veces</th><th>Mediana</th><th>Máximo</th><th>Clientes</th><th>Última</th></tr></thead>
                        <tbody>
                            <?php foreach ($lentas as $l): ?>
                                <tr style="border-top:1px solid var(--border-color, #e2e8f0);">
                                    <td style="padding:4px 8px 4px 0;font-family:monospace;"><?= htmlspecialchars($l['pagina'] . ($l['accion'] !== '' ? ' · ' . $l['accion'] : '')) ?></td>
                                    <td><?= (int) $l['veces'] ?></td>
                                    <td><?= number_format($l['mediana_ms']) ?> ms</td>
                                    <td><?= number_format($l['max_ms']) ?> ms</td>
                                    <td><?= htmlspecialchars($l['clientes']) ?></td>
                                    <td><?= htmlspecialchars(substr($l['ultima'], 0, 16)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>

            <!-- Action Cards -->
            <div class="cards-section" style="grid-template-columns: 1fr 1fr;">

                <!-- ═══════════ CREAR NUEVO CLIENTE (full-width) ═══════════ -->
                <div class="form-card" style="grid-column: 1 / -1;">
                    <h3>
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" />
                        </svg>
                        Crear Nuevo Cliente
                    </h3>
                    <form method="post" enctype="multipart/form-data" id="createForm">
                        <input type="hidden" name="action" value="create">

                        <!-- ── Datos básicos ── -->
                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0.75rem;">
                            <div class="form-group">
                                <label class="form-label">Código *</label>
                                <input type="text" class="form-input" name="code" placeholder="ej: kino" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Nombre *</label>
                                <input type="text" class="form-input" name="name" placeholder="KINO Company" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Contraseña *</label>
                                <input type="password" class="form-input" name="password" required>
                            </div>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0.75rem;">
                            <div class="form-group">
                                <label class="form-label">📧 Correo Electrónico</label>
                                <input type="email" class="form-input" name="email" placeholder="cliente@empresa.com">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Título del Dashboard</label>
                                <input type="text" class="form-input" name="titulo" placeholder="Mi Empresa">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Colores</label>
                                <div class="color-row">
                                    <div>
                                        <input type="color" name="color_primario" value="#3b82f6">
                                        <label>Primario</label>
                                    </div>
                                    <div>
                                        <input type="color" name="color_secundario" value="#64748b">
                                        <label>Secundario</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ── Dirección y funciones (todo queda listo en este mismo paso) ── -->
                        <div style="display:flex;flex-wrap:wrap;gap:0.75rem;">
                            <div class="form-group" style="flex:1 1 220px;">
                                <label class="form-label">🌐 Subdominio</label>
                                <input type="text" class="form-input" name="subdominio" placeholder="igual al código"
                                    pattern="[a-zA-Z0-9-]{2,40}" title="Letras, números o guiones">
                                <small class="client-meta">Vacío = el código (codigo.<?= htmlspecialchars(APP_BASE_DOMAIN) ?>). Se revisa que no lo use otro cliente.</small>
                            </div>
                            <div class="form-group" style="flex:2 1 300px;">
                                <label class="form-label">⚙️ Funciones activas</label>
                                <div style="display:flex;flex-wrap:wrap;gap:0.25rem 1rem;">
                                    <?php foreach (KT_FUNCIONES as $fk => $fd): ?>
                                        <label class="client-meta" style="display:flex;gap:0.35rem;align-items:center;" title="<?= htmlspecialchars($fd['detalle']) ?>">
                                            <input type="checkbox" name="funciones[]" value="<?= $fk ?>" checked> <?= htmlspecialchars($fd['nombre']) ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>

                        <!-- ── Opciones adicionales ── -->
                        <div
                            style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0.75rem; margin-top: 0.5rem;">
                            <div class="form-group">
                                <label class="form-label">🖼️ Logo (PNG/JPG)</label>
                                <input type="file" class="form-input" name="logo_file" accept=".png,.jpg,.jpeg,.gif"
                                    style="padding: 0.5rem;">
                                <p style="font-size: 0.7rem; color: var(--text-muted); margin-top: 0.25rem;">
                                    Recomendado: 200x80px
                                </p>
                            </div>
                            <div class="form-group">
                                <label class="form-label">🗄️ Archivo SQL (phpMyAdmin export)</label>
                                <input type="file" class="form-input" name="sql_file" accept=".sql"
                                    style="padding: 0.5rem;">
                                <p style="font-size: 0.7rem; color: var(--text-muted); margin-top: 0.25rem;">
                                    Tablas <code>documents</code> + <code>codes</code>
                                </p>
                            </div>
                            <div class="form-group">
                                <label class="form-label">📦 ZIP con PDFs (opcional)</label>
                                <input type="file" class="form-input" name="zip_file" accept=".zip"
                                    style="padding: 0.5rem;">
                                <p style="font-size: 0.7rem; color: var(--text-muted); margin-top: 0.25rem;">
                                    Si > 400MB, usa lotes después de crear
                                </p>
                            </div>
                        </div>

                        <div class="form-group"
                            style="padding: 0.75rem; background: rgba(59,130,246,0.05); border-radius: var(--radius-md); border: 1px dashed var(--border-color); margin-top: 0.5rem;">
                            <label class="form-label" style="display: flex; align-items: center; gap: 0.5rem;">
                                <input type="checkbox" name="copy_kino_data">
                                <span>📦 Copiar datos de referencia de KINO (119 docs + 18,400 códigos)</span>
                            </label>
                        </div>

                        <button type="submit" class="btn btn-primary"
                            style="width: 100%; margin-top: 0.75rem; font-size: 1rem; padding: 0.75rem;">
                            🚀 Crear Cliente
                        </button>
                    </form>
                </div>

                <!-- ═══════════ ENLAZAR PDFs POR LOTES ═══════════ -->
                <div class="form-card" id="batchZipCard" style="<?= !empty($createdClientCode) ? '' : '' ?>">
                    <h3>
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                        </svg>
                        📦 Enlazar PDFs por Lotes
                    </h3>
                    <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 1rem;">
                        Sube ZIPs con PDFs para enlazar a documentos ya importados. Puedes repetir varias veces (~400MB
                        por lote).
                    </p>
                    <form id="batchZipForm" enctype="multipart/form-data">
                        <div class="form-group">
                            <label class="form-label">Cliente destino *</label>
                            <select class="form-select" aria-label="Cliente" name="client_code" id="batchClient" required>
                                <option value="">Seleccione cliente...</option>
                                <?php foreach ($clientCodes as $c): ?>
                                    <option value="<?= htmlspecialchars($c) ?>" <?= (!empty($createdClientCode) && $c === $createdClientCode) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">📦 ZIP con PDFs *</label>
                            <input type="file" class="form-input" name="zip_file" accept=".zip" required
                                style="padding: 0.5rem;">
                        </div>
                        <button type="button" class="btn btn-primary" style="width: 100%;" onclick="submitBatchZip()"
                            id="batchBtn">
                            📦 Subir y Enlazar Lote
                        </button>
                        <div id="batchResult" style="margin-top: 0.75rem; font-size: 0.85rem; display: none;"></div>
                        <div id="batchHistory" style="margin-top: 0.5rem; font-size: 0.8rem;"></div>
                    </form>
                </div>

                <!-- ═══════════ CLONAR CLIENTE ═══════════ -->
                <div class="form-card">
                    <h3>
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                        </svg>
                        Clonar Cliente (con datos)
                    </h3>
                    <form method="post">
                        <input type="hidden" name="action" value="clone">
                        <div class="form-group">
                            <label class="form-label">Cliente origen *</label>
                            <select class="form-select" name="source" required>
                                <option value="">Seleccione cliente a clonar...</option>
                                <?php foreach ($clientCodes as $c): ?>
                                    <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Nuevo código *</label>
                                <input type="text" class="form-input" name="new_code" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Nuevo nombre *</label>
                                <input type="text" class="form-input" name="new_name" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Contraseña *</label>
                            <input type="password" class="form-input" name="new_password" required>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">Clonar Cliente</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Modal -->
    <div class="modal-overlay" id="editModal">
        <div class="modal">
            <h3>Editar Cliente</h3>
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="action" value="update_colors">
                <input type="hidden" name="client_code" id="editClientCode">
                <div class="form-group">
                    <label class="form-label">Título del Dashboard</label>
                    <input type="text" class="form-input" name="titulo" id="editTitulo">
                </div>
                <div class="form-group">
                    <label class="form-label">📧 Correo Electrónico</label>
                    <input type="email" class="form-input" name="email" id="editEmail"
                        placeholder="cliente@empresa.com">
                </div>
                <div class="form-group">
                    <label class="form-label">Colores</label>
                    <div class="color-row">
                        <div>
                            <input type="color" name="color_primario" id="editColorP">
                            <label>Primario</label>
                        </div>
                        <div>
                            <input type="color" name="color_secundario" id="editColorS">
                            <label>Secundario</label>
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">🖼️ Logo del Cliente</label>
                    <div id="currentLogoPreview" style="margin-bottom: 0.5rem;"></div>
                    <input type="hidden" name="remove_logo" id="removeLogo" value="">
                    <div id="logoRemoveBtn" style="display: none; margin-bottom: 0.5rem;">
                        <button type="button" class="btn btn-danger btn-xs" onclick="markRemoveLogo()">
                            🗑️ Quitar Logo
                        </button>
                    </div>
                    <div id="logoRemovedMsg"
                        style="display: none; margin-bottom: 0.5rem; padding: 0.5rem; background: rgba(239, 68, 68, 0.1); border-radius: 6px; font-size: 0.85rem; color: var(--accent-danger);">
                        ⚠️ El logo se eliminará al guardar.
                        <button type="button" class="btn btn-secondary btn-xs" style="margin-left: 0.5rem;"
                            onclick="cancelRemoveLogo()">Cancelar</button>
                    </div>
                    <input type="file" class="form-input" name="logo_file" id="editLogoFile"
                        accept=".png,.jpg,.jpeg,.gif" style="padding: 0.5rem;">
                    <p style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem;">
                        Dejar vacío para mantener el logo actual
                    </p>
                </div>
                <div class="flex gap-2 mt-4">
                    <button type="submit" class="btn btn-primary">Guardar</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('editModal')">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Password Modal -->
    <div class="modal-overlay" id="passwordModal">
        <div class="modal">
            <h3>Cambiar Contraseña</h3>
            <form method="post">
                <input type="hidden" name="action" value="change_password">
                <input type="hidden" name="client_code" id="pwClientCode">
                <div class="form-group">
                    <label class="form-label">Cliente</label>
                    <input type="text" class="form-input" id="pwClientDisplay" disabled>
                </div>
                <div class="form-group">
                    <label class="form-label">Contraseña Actual</label>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <input type="password" class="form-input" id="pwCurrentDisplay" disabled
                            style="flex:1; font-family: monospace; letter-spacing: 2px;">
                        <button type="button" class="btn btn-secondary btn-xs" onclick="toggleCurrentPw()"
                            style="white-space: nowrap;">👁️ Ver</button>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Nueva Contraseña *</label>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <input type="password" class="form-input" name="new_password" id="pwNewInput" required
                            style="flex:1;">
                        <button type="button" class="btn btn-secondary btn-xs" onclick="toggleNewPw()"
                            style="white-space: nowrap;">👁️ Ver</button>
                    </div>
                </div>
                <div class="flex gap-2 mt-4">
                    <button type="submit" class="btn btn-primary">Cambiar Contraseña</button>
                    <button type="button" class="btn btn-secondary"
                        onclick="closeModal('passwordModal')">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Subdomain Modal -->
    <div id="subdomainModal" class="modal-overlay">
        <div class="modal">
            <h3>🔗 Enlaces del cliente</h3>
            <form method="post">
                <input type="hidden" name="action" value="update_subdomain">
                <input type="hidden" name="sub_code" id="subCode">
                <div class="form-group" style="margin-bottom: 1rem;">
                    <label class="form-label">Cliente</label>
                    <input type="text" id="subClientDisplay" class="form-input" disabled>
                </div>
                <div class="form-group" style="margin-bottom: 1rem;">
                    <label class="form-label">Enlace (subdominio)</label>
                    <div style="display: flex; align-items: center; gap: 0;">
                        <input type="text" name="subdominio" id="subdomainInput" class="form-input"
                            placeholder="mi-empresa" pattern="[a-z0-9\-]+"
                            style="border-radius: var(--radius-sm) 0 0 var(--radius-sm); text-align: right;">
                        <span
                            style="background: var(--bg-primary); border: 1px solid var(--border-color); border-left: none; padding: 0.5rem 0.75rem; border-radius: 0 var(--radius-sm) var(--radius-sm) 0; font-size: 0.85rem; color: var(--text-muted); white-space: nowrap;">.<?= htmlspecialchars(APP_BASE_DOMAIN) ?></span>
                    </div>
                    <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Solo letras, números y
                        guiones. Dejar vacío usa el código del cliente.</small>
                </div>
                <div id="subPreview" style="margin-bottom: 1rem; font-size: 0.85rem; color: var(--text-secondary);">
                </div>
                <div id="subWarn" style="display:none; margin-bottom: 1rem; font-size: 0.8rem; color: #b45309;"></div>
                <div class="flex gap-2">
                    <button type="submit" class="btn btn-primary">Guardar enlace</button>
                    <button type="button" class="btn btn-secondary"
                        onclick="closeModal('subdomainModal')">Cerrar</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openEditModal(code, titulo, email, colorP, colorS) {
            document.getElementById('editClientCode').value = code;
            document.getElementById('editTitulo').value = titulo || '';
            document.getElementById('editEmail').value = email || '';
            document.getElementById('editColorP').value = colorP || '#3b82f6';
            document.getElementById('editColorS').value = colorS || '#64748b';

            // Reset logo state
            document.getElementById('removeLogo').value = '';
            document.getElementById('logoRemovedMsg').style.display = 'none';
            const editLogoFile = document.getElementById('editLogoFile');
            if (editLogoFile) editLogoFile.style.display = '';

            // Detect and show current logo
            const preview = document.getElementById('currentLogoPreview');
            const removeBtn = document.getElementById('logoRemoveBtn');
            preview.innerHTML = '';
            removeBtn.style.display = 'none';

            const extensions = ['png', 'jpg', 'jpeg', 'gif'];
            let found = false;
            let checksLeft = extensions.length;

            extensions.forEach(ext => {
                if (found) return;
                const img = new Image();
                const src = '../clients/' + code + '/logo.' + ext + '?t=' + Date.now();
                img.onload = function () {
                    if (found) return;
                    found = true;
                    preview.innerHTML = '<img src="' + src + '" style="max-height: 60px; max-width: 180px; object-fit: contain; border-radius: 6px; border: 1px solid var(--border-color);">';
                    removeBtn.style.display = 'block';
                };
                img.onerror = function () {
                    checksLeft--;
                    if (checksLeft === 0 && !found) {
                        preview.innerHTML = '<span style="font-size: 0.85rem; color: var(--text-muted);">Sin logo</span>';
                    }
                };
                img.src = src;
            });

            document.getElementById('editModal').classList.add('active');
        }

        function markRemoveLogo() {
            document.getElementById('removeLogo').value = '1';
            document.getElementById('currentLogoPreview').innerHTML = '';
            document.getElementById('logoRemoveBtn').style.display = 'none';
            document.getElementById('logoRemovedMsg').style.display = 'block';
            document.getElementById('editLogoFile').style.display = 'none';
        }

        function cancelRemoveLogo() {
            document.getElementById('removeLogo').value = '';
            document.getElementById('logoRemovedMsg').style.display = 'none';
            document.getElementById('editLogoFile').style.display = '';
            // Re-trigger modal to reload preview
            const code = document.getElementById('editClientCode').value;
            const titulo = document.getElementById('editTitulo').value;
            const email = document.getElementById('editEmail').value;
            const colorP = document.getElementById('editColorP').value;
            const colorS = document.getElementById('editColorS').value;
            openEditModal(code, titulo, email, colorP, colorS);
        }

        function openPasswordModal(code, currentPw) {
            document.getElementById('pwClientCode').value = code;
            document.getElementById('pwClientDisplay').value = code;
            document.getElementById('pwCurrentDisplay').value = currentPw || '(no registrada)';
            document.getElementById('pwCurrentDisplay').type = 'password';
            document.getElementById('pwCurrentDisplay').dataset.plain = currentPw || '';
            if (document.getElementById('pwNewInput')) {
                document.getElementById('pwNewInput').value = '';
                document.getElementById('pwNewInput').type = 'password';
            }
            document.getElementById('passwordModal').classList.add('active');
        }

        function toggleCurrentPw() {
            const el = document.getElementById('pwCurrentDisplay');
            el.type = el.type === 'password' ? 'text' : 'password';
        }

        function toggleNewPw() {
            const el = document.getElementById('pwNewInput');
            el.type = el.type === 'password' ? 'text' : 'password';
        }

        function togglePw(code, plain) {
            const el = document.getElementById('pw_' + code);
            if (!el) return;
            if (el.dataset.visible === '1') {
                el.textContent = '••••••';
                el.dataset.visible = '0';
            } else {
                el.textContent = plain || '(no registrada)';
                el.dataset.visible = '1';
            }
        }

        function confirmDeleteClient(code) {
            // Paso 1: Confirmación general
            if (!confirm('⚠️ ATENCIÓN: Vas a eliminar el cliente "' + code + '".\n\nEsto borrará PERMANENTEMENTE:\n• Base de datos completa\n• Todos los PDFs y archivos\n• Todos los códigos y documentos\n• Página pública\n\n¿Deseas continuar?')) {
                return false;
            }
            // Paso 2: Escribir ELIMINAR para confirmar
            const typed = prompt('🔐 ÚLTIMA CONFIRMACIÓN\n\nPara eliminar "' + code + '" y todos sus datos,\nescribe la palabra:  ELIMINAR');
            if (typed === null) return false;
            if (typed.trim().toUpperCase() !== 'ELIMINAR') {
                alert('❌ No escribiste ELIMINAR. Eliminación cancelada.');
                return false;
            }
            return true;
        }

        const KT_BASE_DOMAIN = <?= json_encode(APP_BASE_DOMAIN) ?>;
        let ktSubAntes = '';
        function openSubdomainModal(code, currentSub) {
            ktSubAntes = currentSub || code;
            document.getElementById('subCode').value = code;
            document.getElementById('subClientDisplay').value = code;
            document.getElementById('subdomainInput').value = currentSub || '';
            document.getElementById('subdomainInput').placeholder = code;
            updateSubPreview();
            document.getElementById('subdomainModal').classList.add('active');
        }

        function updateSubPreview() {
            const input = document.getElementById('subdomainInput');
            const code = document.getElementById('subCode').value;
            const val = (input.value.trim().toLowerCase().replace(/[^a-z0-9-]/g, '') || code);
            const host = 'https://' + val + '.' + KT_BASE_DOMAIN;
            const enlaces = [
                ['🔐 Entrar (usuarios del cliente)', host + '/'],
                ['🔎 Buscador público', host + '/modules/Buscador/'],
                ['🔎 Buscador público (enlace largo)', 'https://' + KT_BASE_DOMAIN + '/modules/Buscador/?cliente=' + encodeURIComponent(code)],
            ];
            if (val !== code) enlaces.push(['↪️ También entra con el código', 'https://' + code + '.' + KT_BASE_DOMAIN + '/']);
            const box = document.getElementById('subPreview');
            box.innerHTML = '<div style="font-weight:600;margin-bottom:.35rem;">Enlaces para entrar:</div>';
            enlaces.forEach(([nombre, url]) => {
                const fila = document.createElement('div');
                fila.style.cssText = 'display:flex;align-items:center;gap:.4rem;margin-bottom:.35rem;flex-wrap:wrap;';
                const txt = document.createElement('div');
                txt.style.cssText = 'flex:1;min-width:0;overflow-wrap:anywhere;';
                txt.innerHTML = '<small>' + nombre + '</small><br>';
                const a = document.createElement('a');
                a.href = url; a.target = '_blank'; a.textContent = url;
                a.style.color = 'var(--accent-primary)';
                txt.appendChild(a);
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'btn btn-secondary btn-xs'; b.textContent = '📋 Copiar';
                b.onclick = () => {
                    const listo = () => { b.textContent = '✓ Copiado'; setTimeout(() => b.textContent = '📋 Copiar', 1500); };
                    if (navigator.clipboard) navigator.clipboard.writeText(url).then(listo, () => prompt('Copia el enlace:', url));
                    else prompt('Copia el enlace:', url);
                };
                fila.appendChild(txt); fila.appendChild(b); box.appendChild(fila);
            });
            const warn = document.getElementById('subWarn');
            if (val !== ktSubAntes && ktSubAntes !== code) {
                warn.style.display = 'block';
                warn.textContent = '⚠️ Al guardar, el enlace actual ' + ktSubAntes + '.' + KT_BASE_DOMAIN + ' deja de funcionar. Avisa al cliente del enlace nuevo.';
            } else {
                warn.style.display = 'none';
            }
        }
        document.addEventListener('DOMContentLoaded', () => {
            const subInput = document.getElementById('subdomainInput');
            if (subInput) subInput.addEventListener('input', updateSubPreview);
        });

        function closeModal(id) {
            document.getElementById(id).classList.remove('active');
        }

        // Close modal on overlay click
        document.querySelectorAll('.modal-overlay').forEach(overlay => {
            overlay.addEventListener('click', (e) => {
                if (e.target === overlay) {
                    overlay.classList.remove('active');
                }
            });
        });

        // Batch ZIP upload via AJAX
        let batchCount = 0;
        async function submitBatchZip() {
            const form = document.getElementById('batchZipForm');
            const btn = document.getElementById('batchBtn');
            const resultDiv = document.getElementById('batchResult');
            const clientCode = document.getElementById('batchClient').value;

            if (!clientCode) { alert('Seleccione un cliente.'); return; }

            const zipInput = form.querySelector('input[name="zip_file"]');
            if (!zipInput.files.length) { alert('Seleccione un archivo ZIP.'); return; }

            btn.disabled = true;
            btn.textContent = '⏳ Subiendo...';
            resultDiv.style.display = 'block';
            resultDiv.innerHTML = '⏳ Subiendo y enlazando PDFs...';

            // We need to set the session to the target client temporarily
            const formData = new FormData();
            formData.append('zip_file', zipInput.files[0]);
            formData.append('client_code', clientCode);

            try {
                batchCount++;
                const response = await fetch('../modules/importar_datos/link_zip_admin.php', {
                    method: 'POST',
                    body: formData
                });

                const text = await response.text();
                let result;
                try { result = JSON.parse(text); } catch (e) {
                    resultDiv.innerHTML = '❌ Respuesta inválida: ' + text.substring(0, 200);
                    btn.disabled = false;
                    btn.textContent = '📦 Subir y Enlazar Lote';
                    return;
                }

                let html = '';
                if (result.success) {
                    html += `<div style="color: var(--accent-success);">✅ Lote #${batchCount} completado</div>`;
                    if (result.pending !== undefined) {
                        html += `<div>📊 Documentos sin PDF: <strong>${result.pending}</strong></div>`;
                        if (result.pending === 0) {
                            html += `<div style="color: var(--accent-success);">🎉 ¡Todos los documentos tienen PDF!</div>`;
                        }
                    }
                } else {
                    html += `<div style="color: var(--accent-danger);">❌ ${result.error || 'Error desconocido'}</div>`;
                }

                // Show all logs in scrollable container
                if (result.logs && result.logs.length > 0) {
                    html += `<div style="margin-top: 0.75rem; max-height: 180px; overflow-y: auto; background: rgba(0,0,0,0.2); border-radius: 8px; padding: 0.5rem 0.75rem; border: 1px solid var(--border-color);">`;
                    result.logs.forEach(l => {
                        const color = l.type === 'success' ? '#4ade80' : l.type === 'warn' || l.type === 'warning' ? '#fbbf24' : l.type === 'error' ? '#f87171' : 'var(--text-muted)';
                        html += `<div style="font-size: 0.75rem; color: ${color}; padding: 2px 0; font-family: var(--font-mono);">${l.msg}</div>`;
                    });
                    html += `</div>`;
                }

                // Orphan documents (have codes but no PDF) — open by default
                if (result.orphan_docs && result.orphan_docs.length > 0) {
                    html += `<div style="margin-top: 1rem; border: 1px solid rgba(251, 191, 36, 0.3); border-radius: 10px; padding: 1rem; background: rgba(251, 191, 36, 0.05);">
                        <div style="font-weight: 600; color: #fbbf24; margin-bottom: 0.75rem; display: flex; justify-content: space-between; align-items: center;">
                            <span>⚠️ ${result.orphan_docs.length} documentos sin PDF</span>
                            <button onclick="this.closest('div').parentElement.querySelector('.orphan-table-wrap').style.display = this.closest('div').parentElement.querySelector('.orphan-table-wrap').style.display === 'none' ? 'block' : 'none'" style="background: none; border: 1px solid rgba(251,191,36,0.3); color: #fbbf24; padding: 4px 12px; border-radius: 6px; cursor: pointer; font-size: 0.75rem;">Ocultar/Mostrar</button>
                        </div>
                        <div class="orphan-table-wrap" style="max-height: 400px; overflow-y: auto; border-radius: 8px; border: 1px solid var(--border-color);">
                            <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                                <thead><tr style="background: rgba(251, 191, 36, 0.15); position: sticky; top: 0;">
                                    <th style="padding: 8px 10px; text-align: left; color: #fbbf24; font-weight: 600;">ID</th>
                                    <th style="padding: 8px 10px; text-align: left; color: #fbbf24; font-weight: 600;">Nombre</th>
                                    <th style="padding: 8px 10px; text-align: left; color: #fbbf24; font-weight: 600;">Tipo</th>
                                    <th style="padding: 8px 10px; text-align: left; color: #fbbf24; font-weight: 600;">Archivo esperado</th>
                                    <th style="padding: 8px 10px; text-align: center; color: #fbbf24; font-weight: 600;">Códigos</th>
                                </tr></thead>
                                <tbody>
                                ${result.orphan_docs.map(d => `<tr style="border-bottom: 1px solid var(--border-color);">
                                    <td style="padding: 6px 10px; color: var(--text-muted); font-family: var(--font-mono);">${d.id}</td>
                                    <td style="padding: 6px 10px; font-weight: 500;">${d.numero}</td>
                                    <td style="padding: 6px 10px; color: var(--text-secondary); font-size: 0.75rem;">${d.tipo || '—'}</td>
                                    <td style="padding: 6px 10px; font-family: var(--font-mono); font-size: 0.75rem; color: var(--text-secondary);">${d.original_path || '—'}</td>
                                    <td style="padding: 6px 10px; text-align: center; font-weight: 600;">${d.codes}</td>
                                </tr>`).join('')}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                }

                // Orphan PDFs (uploaded but no codes linked) — open by default
                if (result.orphan_pdfs && result.orphan_pdfs.length > 0) {
                    html += `<div style="margin-top: 0.75rem; border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 10px; padding: 1rem; background: rgba(239, 68, 68, 0.05);">
                        <div style="font-weight: 600; color: #f87171; margin-bottom: 0.75rem;">❌ ${result.orphan_pdfs.length} PDFs sin códigos vinculados</div>
                        <div style="max-height: 250px; overflow-y: auto; border-radius: 8px;">
                            ${result.orphan_pdfs.map(p => `<div style="padding: 6px 10px; border-bottom: 1px solid rgba(239,68,68,0.1); font-size: 0.8rem; display: flex; gap: 0.5rem; align-items: center;"><span>📄</span> <span style="font-weight: 500;">${p.numero}</span> <span style="color: var(--text-muted); font-family: var(--font-mono); font-size: 0.75rem;">${p.path || ''}</span></div>`).join('')}
                        </div>
                    </div>`;
                }

                resultDiv.innerHTML = html;

                // Reset file input for next batch
                zipInput.value = '';

            } catch (err) {
                resultDiv.innerHTML = '❌ Error de conexión: ' + err.message;
            }

            btn.disabled = false;
            btn.textContent = '📦 Subir y Enlazar Lote';
        }
        // Enviar enlace de recuperación por email
        async function sendResetEmail(code) {
            const btn = document.getElementById('resetBtn_' + code);
            if (!btn) return;
            const origText = btn.textContent;
            btn.disabled = true;
            btn.textContent = '⏳ Enviando...';

            try {
                const formData = new FormData();
                formData.append('ajax_action', 'send_reset_email');
                formData.append('client_code', code);

                const resp = await fetch('panel.php', { method: 'POST', body: formData });
                const data = await leerJson(resp);

                if (data.success) {
                    btn.textContent = '✅ Enviado';
                    btn.style.color = 'var(--accent-success)';
                    setTimeout(() => { btn.textContent = origText; btn.style.color = ''; btn.disabled = false; }, 3000);
                } else {
                    btn.textContent = '❌ ' + (data.error || 'Error');
                    btn.style.color = 'var(--accent-danger)';
                    setTimeout(() => { btn.textContent = origText; btn.style.color = ''; btn.disabled = false; }, 4000);
                }
            } catch (err) {
                btn.textContent = '❌ Error de red';
                setTimeout(() => { btn.textContent = origText; btn.disabled = false; }, 3000);
            }
        }
    </script>

    <!-- Modal Página Pública -->
    <div class="modal-overlay" id="publicPageModal" style="display:none;">
        <div class="modal" style="max-width: 600px; max-height: 90vh; overflow-y: auto;">
            <h3 style="margin-bottom: 1rem;">🌐 Página Pública</h3>
            <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.5rem;" id="ppLinkInfo"></p>
            <form method="post" id="publicPageForm">
                <input type="hidden" name="action" value="update_public_page">
                <input type="hidden" name="pp_code" id="ppCode">

                <div class="form-group">
                    <label>Título introductorio</label>
                    <input type="text" name="pp_intro_titulo" id="ppIntroTitulo" class="form-control"
                        placeholder="Estimados clientes y autoridades competentes:">
                </div>

                <div class="form-group">
                    <label>Texto introductorio</label>
                    <textarea name="pp_intro_texto" id="ppIntroTexto" class="form-control" rows="2"
                        placeholder="Hemos desarrollado esta aplicación para facilitar..."></textarea>
                </div>

                <div class="form-group">
                    <label>Instrucciones (una por línea)</label>
                    <textarea name="pp_instrucciones" id="ppInstrucciones" class="form-control" rows="4"
                        placeholder="Busque el código del producto...&#10;Ingrese el código en MAYÚSCULAS...&#10;La aplicación arrojará los documentos...&#10;Haga clic en VER PDF para visualizar..."></textarea>
                </div>

                <hr style="margin: 1rem 0;">
                <h4 style="font-size: 0.9rem; margin-bottom: 0.5rem;">Footer</h4>

                <div class="form-group">
                    <label>Texto principal del footer</label>
                    <input type="text" name="pp_footer_texto" id="ppFooterTexto" class="form-control"
                        placeholder="KINO COMPANY S.A.S importador directo de...">
                </div>
                <div class="form-group">
                    <label>Ubicación</label>
                    <input type="text" name="pp_footer_ubicacion" id="ppFooterUbicacion" class="form-control"
                        placeholder="Medellín – Bogotá – Panamá">
                </div>
                <div class="form-group">
                    <label>Teléfono</label>
                    <input type="text" name="pp_footer_telefono" id="ppFooterTelefono" class="form-control"
                        placeholder="+57 318 5640716">
                </div>
                <div class="form-group">
                    <label>URL / Sitio web</label>
                    <input type="text" name="pp_footer_url" id="ppFooterUrl" class="form-control"
                        placeholder="https://ejemplo.com">
                </div>

                <hr style="margin: 1rem 0;">
                <div class="form-group">
                    <label>Aviso Legal</label>
                    <textarea name="pp_aviso_legal" id="ppAvisoLegal" class="form-control" rows="3"
                        placeholder="Los documentos disponibles en esta plataforma son propiedad exclusiva de..."></textarea>
                </div>

                <div style="display: flex; gap: 0.5rem; margin-top: 1rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;">💾 Guardar</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('publicPageModal')"
                        style="flex:1;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        async function openPublicPageModal(code) {
            document.getElementById('ppCode').value = code;
            const baseUrl = window.location.origin + window.location.pathname.replace('/Admin-gestor/panel.php', '');
            document.getElementById('ppLinkInfo').innerHTML =
                '🔗 Enlace público: <a href="' + baseUrl + '/modules/Buscador/?cliente=' + code + '" target="_blank" style="color:var(--accent-primary);">' + baseUrl + '/modules/Buscador/?cliente=' + code + '</a>';

            // Default example texts
            const defaults = {
                ppIntroTitulo: 'Estimados clientes y autoridades competentes:',
                ppIntroTexto: 'Hemos desarrollado esta aplicación para facilitar la consulta y verificación de documentos asociados a los productos que importamos y distribuimos.',
                ppInstrucciones: 'Busque el código del producto en la etiqueta o empaque.\nIngrese el código en el campo de búsqueda en MAYÚSCULAS.\nLa aplicación arrojará los documentos vinculados a ese código.\nHaga clic en VER PDF para visualizar el documento.',
                ppFooterTexto: 'KINO COMPANY S.A.S importador directo de productos de alta calidad.',
                ppFooterUbicacion: 'Medellín – Bogotá – Panamá',
                ppFooterTelefono: '+57 318 5640716',
                ppFooterUrl: 'https://ejemplo.com',
                ppAvisoLegal: 'Los documentos disponibles en esta plataforma son propiedad exclusiva de la empresa y se proporcionan únicamente con fines informativos y de verificación.'
            };

            // Load existing data via AJAX, fallback to defaults
            let loaded = false;
            try {
                const resp = await fetch('panel.php?get_public_page=' + encodeURIComponent(code));
                const data = await leerJson(resp);
                if (data && data.codigo) {
                    document.getElementById('ppIntroTitulo').value = data.intro_titulo || '';
                    document.getElementById('ppIntroTexto').value = data.intro_texto || '';
                    document.getElementById('ppInstrucciones').value = data.instrucciones || '';
                    document.getElementById('ppFooterTexto').value = data.footer_texto || '';
                    document.getElementById('ppFooterUbicacion').value = data.footer_ubicacion || '';
                    document.getElementById('ppFooterTelefono').value = data.footer_telefono || '';
                    document.getElementById('ppFooterUrl').value = data.footer_url || '';
                    document.getElementById('ppAvisoLegal').value = data.aviso_legal || '';
                    loaded = true;
                }
            } catch (e) { /* no data yet */ }

            // If no saved data, fill with example defaults
            if (!loaded) {
                Object.keys(defaults).forEach(id => {
                    document.getElementById(id).value = defaults[id];
                });
            }

            document.getElementById('publicPageModal').style.display = 'flex';
        }
    </script>
    <!-- ═══════ MODAL DE PROGRESO GLOBAL ═══════ -->
    <div class="progress-overlay" id="progressOverlay">
        <div class="progress-box">
            <div class="progress-spinner" id="progressSpinner"></div>
            <div class="progress-title" id="progressTitle">Procesando...</div>
            <div class="progress-steps" id="progressSteps"></div>
            <div class="progress-bar-track">
                <div class="progress-bar-fill" id="progressBar"></div>
            </div>
            <div class="progress-result" id="progressResult" style="display:none;"></div>
            <button class="progress-close" id="progressClose" style="display:none;"
                onclick="closeProgress()">Cerrar</button>
        </div>
    </div>

    <script>
        // ═══════ SISTEMA DE PROGRESO ═══════
        const progressMsgs = {
            'create': ['🚀 Creando estructura del cliente...', 'Generando base de datos...', 'Configurando colores y datos...', 'Procesando archivos adjuntos...', 'Finalizando...'],
            'clone': ['📋 Verificando cliente origen...', 'Copiando estructura...', 'Clonando base de datos...', 'Finalizando...'],
            'change_password': ['🔑 Actualizando contraseña...'],
            'update_colors': ['✏️ Actualizando configuración...', 'Procesando logo...'],
            'import_sql': ['📥 Leyendo archivo SQL...', 'Importando documentos...', 'Importando códigos...', 'Enlazando PDFs...'],
            'toggle': ['⏸️ Cambiando estado del cliente...'],
            'delete': ['🗑️ Eliminando archivos...', 'Eliminando registros...', 'Limpiando...'],
            'diagnose_orphans': ['🔍 Analizando documentos...', 'Contando huérfanos...'],
            'update_public_page': ['🌐 Guardando página pública...'],
            'update_subdomain': ['🔗 Guardando enlace...']
        };

        const progressTitles = {
            'create': 'Creando Nuevo Cliente',
            'clone': 'Clonando Cliente',
            'change_password': 'Cambiando Contraseña',
            'update_colors': 'Actualizando Cliente',
            'import_sql': 'Importando Datos SQL',
            'toggle': 'Cambiando Estado',
            'delete': 'Eliminando Cliente',
            'diagnose_orphans': 'Diagnosticando',
            'update_public_page': 'Guardando Página Pública',
            'update_subdomain': 'Guardando enlace'
        };

        let progressInterval = null;

        function showProgress(action) {
            const overlay = document.getElementById('progressOverlay');
            const spinner = document.getElementById('progressSpinner');
            const title = document.getElementById('progressTitle');
            const steps = document.getElementById('progressSteps');
            const bar = document.getElementById('progressBar');
            const result = document.getElementById('progressResult');
            const closeBtn = document.getElementById('progressClose');

            title.textContent = progressTitles[action] || 'Procesando...';
            steps.textContent = '';
            bar.style.width = '0%';
            result.style.display = 'none';
            result.className = 'progress-result';
            closeBtn.style.display = 'none';
            spinner.style.display = 'block';
            overlay.classList.add('active');

            // Animar pasos
            const msgs = progressMsgs[action] || ['Procesando...'];
            let step = 0;
            steps.textContent = msgs[0];
            bar.style.width = '10%';

            progressInterval = setInterval(() => {
                step++;
                if (step < msgs.length) {
                    steps.textContent = msgs[step];
                    const pct = Math.min(10 + (step / msgs.length) * 70, 80);
                    bar.style.width = pct + '%';
                }
            }, 800);
        }

        function finishProgress(success, msg) {
            clearInterval(progressInterval);
            const spinner = document.getElementById('progressSpinner');
            const bar = document.getElementById('progressBar');
            const result = document.getElementById('progressResult');
            const closeBtn = document.getElementById('progressClose');
            const steps = document.getElementById('progressSteps');

            spinner.style.display = 'none';
            bar.style.width = '100%';
            steps.textContent = '';
            result.style.display = 'block';
            result.className = 'progress-result ' + (success ? 'success' : 'error');
            result.textContent = msg;
            closeBtn.style.display = 'inline-block';
        }

        function closeProgress() {
            document.getElementById('progressOverlay').classList.remove('active');
            // Recargar para reflejar cambios
            window.location.reload();
        }

        // Interceptar TODOS los formularios con method=post (excepto los que ya usan AJAX)
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('form[method="post"]').forEach(form => {
                // Ignorar formularios que ya tienen manejo AJAX propio
                if (form.id === 'batchZipForm') return;
                // La clave de la API se muestra una sola vez en la página que responde: envío normal
                if (form.dataset.sinAjax) return;

                form.addEventListener('submit', async (e) => {
                    const formData = new FormData(form);
                    const action = formData.get('action');
                    if (!action) return; // formularios sin action, dejar pasar normal

                    // Para delete, doble confirmación
                    if (action === 'delete') {
                        const code = formData.get('delete_code');
                        if (!confirmDeleteClient(code)) {
                            e.preventDefault();
                            return;
                        }
                    }

                    e.preventDefault();
                    showProgress(action);

                    try {
                        const resp = await fetch('panel.php', {
                            method: 'POST',
                            body: formData,
                            headers: { 'X-Requested-With': 'XMLHttpRequest' }
                        });

                        const text = await resp.text();
                        let data;
                        try { data = JSON.parse(text); } catch (pe) {
                            // Try to extract JSON from mixed output (PHP warnings + JSON)
                            const jsonMatch = text.match(/\{[\s\S]*\}$/);
                            if (jsonMatch) {
                                try { data = JSON.parse(jsonMatch[0]); } catch (pe2) {
                                    finishProgress(false, '❌ Respuesta inesperada del servidor: ' + text.substring(0, 300));
                                    return;
                                }
                            } else {
                                finishProgress(false, '❌ Respuesta inesperada del servidor: ' + text.substring(0, 300));
                                return;
                            }
                        }

                        if (data.success) {
                            // If orphan diagnostics data is present, show the orphan modal
                            if (data.orphan_data) {
                                closeProgressNoReload();
                                showOrphanModal(data.orphan_data);
                            } else {
                                finishProgress(true, data.message);
                            }
                        } else {
                            finishProgress(false, data.error || data.message || '❌ Error: ' + text.substring(0, 300));
                        }
                    } catch (err) {
                        finishProgress(false, '❌ Error de conexión: ' + err.message);
                    }
                });
            });
        });
        // Close progress without reload
        function closeProgressNoReload() {
            clearInterval(progressInterval);
            document.getElementById('progressOverlay').classList.remove('active');
        }

        // Respuesta JSON del panel. Si la sesión de admin se cerró (p. ej. tras un deploy),
        // el servidor manda la página de login: avisar claro en vez de "Unexpected token '<'".
        async function leerJson(resp) {
            const tipo = resp.headers.get('content-type') || '';
            if (resp.redirected && /login\.php/.test(resp.url) || !tipo.includes('json')) {
                const texto = await resp.text();
                if (resp.redirected || /Acceso Admin|admin_secret/.test(texto)) {
                    if (confirm('Tu sesión de administrador se cerró. ¿Ir a iniciar sesión otra vez?')) location.href = 'login.php';
                    throw new Error('Sesión de administrador cerrada: vuelve a entrar.');
                }
                throw new Error('El servidor respondió con un error (' + resp.status + '). Intenta de nuevo en un momento.');
            }
            return resp.json();
        }

        // ═══════ DIAGNOSE ORPHANS — AJAX DIRECT ═══════
        async function diagnoseOrphans(clientCode, clientName) {
            showProgress('diagnose_orphans');
            try {
                const formData = new FormData();
                formData.append('action', 'diagnose_orphans');
                formData.append('diag_code', clientCode);
                const resp = await fetch('panel.php', {
                    method: 'POST',
                    body: formData,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await leerJson(resp);
                closeProgressNoReload();
                if (data.success && data.orphan_data) {
                    showOrphanModal(data.orphan_data, clientName);
                } else if (data.success) {
                    alert(data.message);
                } else {
                    alert(data.error || 'Error desconocido');
                }
            } catch (err) {
                closeProgressNoReload();
                alert('Error de conexión: ' + err.message);
            }
        }

        // ═══════ ORPHAN MODAL ═══════
        async function relinkServer(clientCode, clientName, aplicar) {
            const box = document.getElementById('relinkResult');
            if (box) box.innerHTML = aplicar ? '⏳ Re-enlazando…' : '⏳ Buscando PDF en el servidor…';
            try {
                const formData = new FormData();
                formData.append('action', 'relink_server');
                formData.append('diag_code', clientCode);
                formData.append('aplicar', aplicar ? '1' : '0');
                const resp = await fetch('panel.php', { method: 'POST', body: formData, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await leerJson(resp);
                if (!data.success || !data.relink_data) { if (box) box.innerHTML = '❌ ' + escHtml(data.error || 'Error'); return; }
                const r = data.relink_data;
                const metodos = { ARCHIVO: 'nombre exacto', CRUCE_REPARADO: 'cruce reparado', NOMBRE_REPARADO: 'tildes corregidas', ARCHIVO_SIN_FECHA: 'nombre sin fecha', NOMBRE: 'nombre del documento' };
                let html = `<div style="margin-bottom:0.4rem;">${escHtml(data.message)}</div>`;
                if (r.enlaces.length) {
                    html += '<ul style="margin:0.25rem 0 0.5rem 1.1rem;max-height:180px;overflow-y:auto;">' + r.enlaces.map(e =>
                        `<li><strong>${escHtml(e.numero)}</strong> ← <span style="font-family:var(--font-mono);font-size:0.75rem;">${escHtml(e.archivo.split('/').pop())}</span> <em style="color:var(--text-muted);">(${metodos[e.metodo] || e.metodo})</em></li>`).join('') + '</ul>';
                }
                if (r.cruces.length) {
                    html += '<div style="color:#fbbf24;">Se corrige el PDF de ' + r.cruces.length + ' documento(s) repetido(s) que tenían el archivo del otro: ' + r.cruces.map(c => escHtml(c.numero_otro) + ' #' + c.id_otro).join(', ') + '</div>';
                }
                if (r.conflictos.length) {
                    html += '<div style="color:#f87171;">Revisar a mano:<br>' + r.conflictos.map(escHtml).join('<br>') + '</div>';
                }
                if (r.sin_archivo.length) {
                    html += `<div style="margin-top:0.4rem;">${aplicar ? 'Siguen' : 'Quedarían'} sin PDF (no están en el servidor: hay que subirlos; la lista se descarga con 📥):</div>`
                        + '<ul style="margin:0.25rem 0 0.5rem 1.1rem;max-height:140px;overflow-y:auto;color:#f87171;">'
                        + r.sin_archivo.map(d => `<li>${escHtml(d.numero)} <span style="color:var(--text-muted);font-size:0.75rem;">#${d.id}</span></li>`).join('') + '</ul>';
                }
                if (!aplicar && (r.enlaces.length || r.cruces.length)) {
                    html += `<button onclick="if (confirm('Se hará un respaldo de la base y luego se enlazarán. ¿Continuar?')) relinkServer('${escHtml(clientCode)}', '${escHtml(clientName)}', true)"
                        style="margin-top:0.5rem;padding:0.5rem 1rem;border-radius:8px;background:#16a34a;color:#fff;border:none;cursor:pointer;">✅ Aplicar</button>`;
                }
                if (aplicar) {
                    html += r.respaldo ? `<div style="color:var(--text-muted);margin-top:0.3rem;">Respaldo previo: ${escHtml(r.respaldo)}</div>` : '';
                    if (box) box.innerHTML = html;
                    setTimeout(() => diagnoseOrphans(clientCode, clientName), 1500); // refrescar la lista
                    return;
                }
                if (box) box.innerHTML = html;
            } catch (err) {
                if (box) box.innerHTML = '❌ Error de conexión: ' + escHtml(err.message);
            }
        }

        // Lista de documentos sin PDF en CSV (se abre con Excel: ; y BOM para las tildes)
        function downloadOrphanList() {
            const lista = window.orphanListData || { code: '', docs: [] };
            const celda = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
            const filas = [['ID', 'Documento', 'Tipo', 'Estado', 'Archivo que corresponde', 'Códigos']]
                .concat(lista.docs.map(d => [d.id, (d.numero || '').trim(), d.tipo, d.estado, d.archivo, d.num_codes || 0]));
            const csv = '\ufeff' + filas.map(f => f.map(celda).join(';')).join('\r\n');
            const a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
            a.download = `sin_pdf_${lista.code}_${new Date().toISOString().slice(0, 10)}.csv`;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
        }

        function showOrphanModal(data, clientName) {
            // Remove existing modal if any
            const existing = document.getElementById('orphanModal');
            if (existing) existing.remove();

            // Sin enlazar (importados sin PDF) + enlace roto (el PDF ya no está en el servidor)
            const orphans = (data.orphan_docs || []).map(d => ({ ...d, estado: 'Sin enlazar', archivo: d.original_path || '' }))
                .concat((data.broken_docs || []).map(d => ({ ...d, estado: 'Enlace roto', archivo: d.original_path || (d.ruta_archivo || '').split('/').pop() })));
            window.orphanListData = { code: data.client_code || '', docs: orphans };
            const code = data.client_code || '';
            const name = clientName || code;

            const modal = document.createElement('div');
            modal.id = 'orphanModal';
            modal.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.7);backdrop-filter:blur(6px);display:flex;justify-content:center;align-items:center;animation:fadeIn 0.2s ease;';

            const statsHtml = `
            <div style="display:flex;gap:1rem;margin-bottom:1.25rem;flex-wrap:wrap;">
                <div style="flex:1;min-width:120px;background:rgba(59,130,246,0.1);border:1px solid rgba(59,130,246,0.2);border-radius:10px;padding:0.75rem 1rem;text-align:center;">
                    <div style="font-size:1.5rem;font-weight:700;color:#60a5fa;">${data.total_docs}</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-top:2px;">Total documentos</div>
                </div>
                <div style="flex:1;min-width:120px;background:rgba(34,197,94,0.1);border:1px solid rgba(34,197,94,0.2);border-radius:10px;padding:0.75rem 1rem;text-align:center;">
                    <div style="font-size:1.5rem;font-weight:700;color:#4ade80;">${data.with_pdf}</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-top:2px;">Con PDF ✅</div>
                </div>
                <div style="flex:1;min-width:120px;background:rgba(251,191,36,0.1);border:1px solid rgba(251,191,36,0.2);border-radius:10px;padding:0.75rem 1rem;text-align:center;">
                    <div style="font-size:1.5rem;font-weight:700;color:#fbbf24;">${orphans.length}</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-top:2px;">Sin PDF ⚠️${data.broken_count ? ` (${data.broken_count} con enlace roto)` : ''}</div>
                </div>
            </div>`;

            let tableHtml = '';
            if (orphans.length > 0) {
                tableHtml = `
            <div style="margin-bottom:0.75rem;display:flex;gap:0.5rem;">
                <input type="text" id="orphanSearchInput" placeholder="🔍 Buscar por nombre, tipo o archivo..." 
                    style="flex:1;min-width:0;padding:10px 14px;border-radius:8px;border:1px solid var(--border-color);background:rgba(0,0,0,0.3);color:var(--text-primary);font-size:0.85rem;outline:none;box-sizing:border-box;"
                    oninput="filterOrphanTable(this.value)">
                <button onclick="downloadOrphanList()" title="Descargar la lista para abrirla en Excel"
                    style="padding:0 1rem;border-radius:8px;background:#16a34a;color:#fff;border:none;cursor:pointer;font-size:0.85rem;white-space:nowrap;">📥 Descargar lista</button>
            </div>
            <div style="max-height:450px;overflow-y:auto;border-radius:10px;border:1px solid var(--border-color);">
                <table id="orphanTable" style="width:100%;border-collapse:collapse;font-size:0.82rem;">
                    <thead>
                        <tr style="background:rgba(251,191,36,0.12);position:sticky;top:0;z-index:1;">
                            <th style="padding:10px 12px;text-align:left;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);width:50px;">ID</th>
                            <th style="padding:10px 12px;text-align:left;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);">Nombre del documento</th>
                            <th style="padding:10px 12px;text-align:left;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);width:120px;">Tipo</th>
                            <th style="padding:10px 12px;text-align:left;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);width:110px;">Estado</th>
                            <th style="padding:10px 12px;text-align:left;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);">Archivo esperado (nombre para enlazar)</th>
                            <th style="padding:10px 12px;text-align:center;color:#fbbf24;font-weight:600;border-bottom:2px solid rgba(251,191,36,0.2);width:70px;">Códigos</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${orphans.map((d, i) => `<tr class="orphan-row" style="border-bottom:1px solid var(--border-color);transition:background 0.15s;${i % 2 === 0 ? '' : 'background:rgba(255,255,255,0.02);'}" onmouseover="this.style.background='rgba(251,191,36,0.06)'" onmouseout="this.style.background='${i % 2 === 0 ? 'transparent' : 'rgba(255,255,255,0.02)'}';">
                            <td style="padding:8px 12px;color:var(--text-muted);font-family:var(--font-mono);font-size:0.75rem;">${d.id}</td>
                            <td style="padding:8px 12px;font-weight:500;">${escHtml(d.numero || '')}</td>
                            <td style="padding:8px 12px;font-size:0.75rem;"><span style="background:rgba(100,116,139,0.2);padding:2px 8px;border-radius:4px;color:var(--text-secondary);">${escHtml(d.tipo || '—')}</span></td>
                            <td style="padding:8px 12px;font-size:0.75rem;color:${d.estado === 'Enlace roto' ? '#f87171' : '#fbbf24'};white-space:nowrap;">${d.estado}</td>
                            <td style="padding:8px 12px;font-family:var(--font-mono);font-size:0.75rem;color:var(--text-secondary);word-break:break-all;">${escHtml(d.archivo || '—')}</td>
                            <td style="padding:8px 12px;text-align:center;font-weight:600;color:${(d.num_codes || 0) > 0 ? '#4ade80' : '#f87171'};">${d.num_codes || 0}</td>
                        </tr>`).join('')}
                    </tbody>
                </table>
            </div>
            <div id="orphanCount" style="margin-top:0.5rem;font-size:0.75rem;color:var(--text-muted);text-align:right;">Mostrando ${orphans.length} de ${orphans.length} documentos</div>`;
            } else {
                tableHtml = `<div style="text-align:center;padding:2rem;color:#4ade80;font-size:1.1rem;">🎉 ¡Todos los documentos tienen PDF vinculado!</div>`;
            }

            modal.innerHTML = `
            <div style="background:var(--bg-secondary,#1e293b);border-radius:16px;padding:2rem;width:90%;max-width:900px;max-height:90vh;overflow-y:auto;box-shadow:0 25px 60px rgba(0,0,0,0.6);animation:progressIn 0.3s ease;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
                    <h2 style="margin:0;font-size:1.15rem;font-weight:700;display:flex;align-items:center;gap:0.5rem;">
                        🔍 Documentos Huérfanos — <span style="color:var(--accent-primary);">${escHtml(name)}</span>
                    </h2>
                    <button onclick="document.getElementById('orphanModal').remove()" 
                        style="background:rgba(255,255,255,0.1);border:none;color:var(--text-primary);width:36px;height:36px;border-radius:50%;cursor:pointer;font-size:1.1rem;display:flex;align-items:center;justify-content:center;transition:background 0.2s;"
                        onmouseover="this.style.background='rgba(239,68,68,0.3)'" onmouseout="this.style.background='rgba(255,255,255,0.1)'">✕</button>
                </div>
                ${statsHtml}
                ${orphans.length > 0 ? `
                <div style="margin-bottom:1rem;padding:0.85rem 1rem;border-radius:10px;background:rgba(59,130,246,0.08);border:1px solid rgba(59,130,246,0.25);">
                    <div style="font-size:0.85rem;margin-bottom:0.5rem;">Si los PDF ya se subieron antes (por ejemplo en un ZIP), pueden estar en el servidor sin enlazar. Esto los busca y los enlaza <strong>sin subir nada</strong>; primero muestra qué haría.</div>
                    <button onclick="relinkServer('${escHtml(code)}', '${escHtml(name)}', false)"
                        style="padding:0.5rem 1rem;border-radius:8px;background:#3b82f6;color:#fff;border:none;cursor:pointer;font-size:0.85rem;">🔗 Re-enlazar con los PDF que ya están en el servidor</button>
                    <div id="relinkResult" style="margin-top:0.75rem;font-size:0.82rem;"></div>
                </div>` : ''}
                ${tableHtml}
                <div style="margin-top:1.25rem;text-align:right;">
                    <button onclick="document.getElementById('orphanModal').remove()" 
                        style="padding:0.6rem 2rem;border-radius:8px;background:var(--accent-primary,#3b82f6);color:#fff;border:none;cursor:pointer;font-size:0.9rem;font-weight:500;transition:filter 0.2s;"
                        onmouseover="this.style.filter='brightness(1.15)'" onmouseout="this.style.filter='none'">Cerrar</button>
                </div>
            </div>`;

            document.body.appendChild(modal);

            // Close on clicking overlay
            modal.addEventListener('click', (e) => {
                if (e.target === modal) modal.remove();
            });

            // Close on Escape key
            const escHandler = (e) => {
                if (e.key === 'Escape') { modal.remove(); document.removeEventListener('keydown', escHandler); }
            };
            document.addEventListener('keydown', escHandler);
        }

        // Filter orphan table rows by search query
        function filterOrphanTable(query) {
            const rows = document.querySelectorAll('#orphanTable .orphan-row');
            const q = query.toLowerCase();
            let visible = 0;
            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                const show = text.includes(q);
                row.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            const countEl = document.getElementById('orphanCount');
            if (countEl) countEl.textContent = `Mostrando ${visible} de ${rows.length} documentos`;
        }

        // HTML escape helper
        function escHtml(str) {
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }
    </script>

<script src="/assets/js/a11y-labels.js"></script>
</body>

</html>