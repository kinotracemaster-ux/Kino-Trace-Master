<?php
/**
 * Print-Optimized PDF Viewer with Highlighting
 * * Optimized Version:
 * - Client-side ONLY highlighting (Mark.js).
 * - Lazy Loading with Auto-Scroll Radar.
 * - Persistent Context Preservation (Hidden Inputs).
 * - Editable Search List.
 */

require_once __DIR__ . '/../../helpers/session_init.php';
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../helpers/tenant.php';

// Verify authentication
if (!isset($_SESSION['client_code'])) {
    header('Location: ../../login.php');
    exit;
}

$clientCode = $_SESSION['client_code'];
$db = open_client_db($clientCode);

// Get parameters
$documentId = isset($_GET['doc']) ? (int) $_GET['doc'] : 0;
$searchTermInput = isset($_GET['term']) ? trim($_GET['term']) : '';
$codesInput = isset($_GET['codes']) ? $_GET['codes'] : '';
$fileParam = isset($_GET['file']) ? $_GET['file'] : '';

// --- LÓGICA DE PROCESAMIENTO DE TÉRMINOS ---
$termsToHighlight = [];

// 1. Añadir 'term' individual (Input manual del textarea)
if (!empty($searchTermInput)) {
    $splitTerms = preg_split('/[\s,\t\n\r]+/', $searchTermInput, -1, PREG_SPLIT_NO_EMPTY);
    if ($splitTerms) {
        $termsToHighlight = array_merge($termsToHighlight, $splitTerms);
    }
}

// 2. Procesar lista de 'codes' (Contexto del sistema)
$codesInputStr = '';
if (!empty($codesInput)) {
    if (is_array($codesInput)) {
        $termsToHighlight = array_merge($termsToHighlight, $codesInput);
        // Aplanar para el input hidden y preservar en el siguiente submit
        $codesInputStr = implode(',', $codesInput);
    } else {
        $splitCodes = preg_split('/[,;\t\n\r]+/', $codesInput, -1, PREG_SPLIT_NO_EMPTY);
        if ($splitCodes) {
            $termsToHighlight = array_merge($termsToHighlight, $splitCodes);
        }
        $codesInputStr = $codesInput;
    }
}

// Limpiar y deduplicar para visualización general en el Textarea
$termsToHighlight = array_unique(array_filter(array_map('trim', $termsToHighlight)));
$searchTerm = implode(' ', $termsToHighlight);

// ⭐ STRICT MODE CONFIGURATION
$mode = isset($_GET['mode']) ? $_GET['mode'] : (isset($_GET['voraz_mode']) ? 'voraz_multi' : 'single');
$strictMode = isset($_GET['strict_mode']) && $_GET['strict_mode'] === 'true';

$hits = [];
$context = [];

if ($strictMode) {
    // Definición:
    // HITS (Naranja/Verde Fuerte) = Lo que el usuario escribe explícitamente en el Textarea ('term').
    // CONTEXT (Verde Suave) = Lo que viene de 'codes' pero NO está en el textarea.

    // 1. Parsear Hits (Manuales)
    if (!empty($searchTermInput)) {
        $hits = preg_split('/[\s,\t\n\r]+/', $searchTermInput, -1, PREG_SPLIT_NO_EMPTY);
    }

    // 2. Parsear Contexto (Sistema)
    $allCodes = [];
    if (!empty($codesInput)) {
        $splitCodes = preg_split('/[,;\t\n\r]+/', $codesInput, -1, PREG_SPLIT_NO_EMPTY);
        if ($splitCodes)
            $allCodes = $splitCodes;
    }

    $hits = array_unique(array_filter(array_map('trim', $hits)));
    $allCodes = array_unique(array_filter(array_map('trim', $allCodes)));

    // El contexto es todo lo automático, menos lo que ya estamos buscando manualmente
    $context = array_diff($allCodes, $hits);

} else {
    // Modo Clásico: Todo lo que está en la lista se busca con la misma prioridad
    $hits = [];
    $context = $termsToHighlight;
}

// --- GESTIÓN DE DOCUMENTO ---
$totalDocs = isset($_GET['total']) ? (int) $_GET['total'] : 1;

if ($documentId <= 0 && empty($fileParam)) {
    die('ID de documento inválido o archivo no especificado');
}

$uploadsDir = CLIENTS_DIR . "/{$clientCode}/uploads/";
$pdfPath = null;
$document = [];

if ($documentId > 0) {
    $stmt = $db->prepare('SELECT * FROM documentos WHERE id = ?');
    $stmt->execute([$documentId]);
    $document = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$document)
        die('Documento no encontrado');
    $pdfPath = resolve_pdf_path($clientCode, $document);
} else {
    // M4: Sanitizar para prevenir path traversal (../../etc/passwd)
    $fileParam = str_replace('\\', '/', $fileParam);
    $fileParam = preg_replace('#(^|/)\.\.(/|$)#', '', $fileParam);
    $fileParam = ltrim($fileParam, '/');
    $pdfPath = $uploadsDir . $fileParam;
    $document = [
        'id' => 0,
        'tipo' => ($mode === 'unified' ? 'Resumen' : 'PDF'),
        'numero' => ($mode === 'unified' ? 'PDF Unificado' : basename($fileParam)),
        'fecha' => date('Y-m-d'),
        'ruta_archivo' => $fileParam
    ];
}

if ((!$pdfPath || !file_exists($pdfPath)) && $documentId > 0) {
    // En vez de un error: pantalla para buscarlo en el servidor o subirlo de nuevo
    header('Location: pdf_faltante.php?doc=' . $documentId . '&volver=' . rawurlencode('viewer.php?' . ($_SERVER['QUERY_STRING'] ?? '')));
    exit;
}
if (!$pdfPath || !file_exists($pdfPath)) {
    $available = get_available_folders($clientCode);
    die("Archivo PDF no encontrado.<br>Ruta: " . htmlspecialchars($pdfPath ?? 'NULL'));
}

// Ruta relativa a uploads/ (la usa el OCR de respaldo para hojas escaneadas)
$relativePath = ltrim(str_replace('\\', '/', str_replace($uploadsDir, '', $pdfPath)), '/');

// PDFs privados: el navegador recibe un enlace firmado que vence (helpers/pdf_acceso.php),
// nunca la ruta estática clients/{codigo}/uploads/... (que ahora da 404)
require_once __DIR__ . '/../../helpers/pdf_acceso.php';
if (!pdf_path_belongs_to_client($pdfPath, $clientCode)) {
    die('Archivo PDF no disponible.');
}
$pdfUrl = kt_pdf_url($pdfPath, KT_PDF_TTL_INTERNO, '../../');
$pdfDescarga = kt_pdf_url($pdfPath, KT_PDF_TTL_INTERNO, '../../', true);
if ($pdfUrl === null) {
    die('Archivo PDF no disponible.');
}
$docIdForOcr = $documentId; // For OCR fallback
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visor Resaltado - <?= htmlspecialchars($document['numero']) ?></title>
    <link rel="stylesheet" href="../../assets/css/styles.css">
    <script src="/assets/vendor/pdfjs/pdf.min.js"></script>
    <!-- M5: Mark.js removido — el visor usa OCR overlays, no text-layer marking -->
    <style>
        /* --- LAYOUT --- */
        .viewer-container {
            display: grid;
            grid-template-columns: 300px 1fr;
            gap: 1.5rem;
            min-height: calc(100vh - 200px);
        }

        @media (max-width: 900px) {
            .viewer-container {
                grid-template-columns: minmax(0, 1fr);
            }

            /* En celular el panel va arriba y NO se queda pegado: antes ocupaba
               dos tercios de la pantalla encima del PDF al bajar al resaltado */
            .viewer-sidebar {
                position: static !important;
                max-height: none !important;
            }

            .viewer-sidebar textarea {
                min-height: 0;
                height: 4.5rem;
            }

            .viewer-main {
                padding: 0.5rem !important;
            }
        }

        .viewer-sidebar {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 1.25rem;
            height: fit-content;
            position: sticky;
            top: 80px;
            max-height: calc(100vh - 100px);
            overflow-y: auto;
        }

        .viewer-main {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 1.5rem;
        }

        /* --- PDF LAYERS --- */
        .pdf-container {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
            min-height: 500px;
        }

        .pdf-page-wrapper {
            position: relative;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            background: white;
            margin-bottom: 1rem;
        }

        .pdf-page-wrapper canvas {
            display: block;
        }

        .text-layer {
            position: absolute;
            left: 0;
            top: 0;
            right: 0;
            bottom: 0;
            overflow: hidden;
            opacity: 1;
            line-height: 1;
        }

        .text-layer span {
            position: absolute;
            white-space: pre;
            color: transparent;
            cursor: text;
        }

        /* --- ESTILOS DE RESALTADO (TIPO MARCADOR) --- */
        .text-layer mark {
            padding: 0;
            margin: 0;
            border-radius: 0;
            color: transparent;
        }

        /* M1: Naranja (Hits Manuales) - Color diferenciado para modo estricto */
        .highlight-hit {
            background-color: rgba(255, 152, 0, 0.70) !important;
            border: none;
            padding: 2px 0;
        }

        /* M1: Verde suave (Contexto Automático) - Diferente a hits */
        .highlight-context {
            background-color: rgba(85, 140, 45, 0.50) !important;
            border: none;
            padding: 2px 0;
        }

        /* --- OCR HIGHLIGHT OVERLAYS (Gradientes por término) --- */
        .ocr-highlight {
            mix-blend-mode: multiply;
            border-radius: 2px;
            cursor: pointer;
            animation: highlightFadeIn 0.25s ease-out;
        }

        /* Colores distintos por término — OPTIMIZADO: mayor opacidad, sin bordes */
        .ocr-highlight[data-term-index="0"] {
            background: linear-gradient(180deg, rgba(85, 140, 45, 0.55) 0%, rgba(85, 140, 45, 0.40) 100%) !important;
        }

        .ocr-highlight[data-term-index="1"] {
            background: linear-gradient(180deg, rgba(33, 150, 243, 0.55) 0%, rgba(33, 150, 243, 0.40) 100%) !important;
        }

        .ocr-highlight[data-term-index="2"] {
            background: linear-gradient(180deg, rgba(255, 152, 0, 0.55) 0%, rgba(255, 152, 0, 0.40) 100%) !important;
        }

        .ocr-highlight[data-term-index="3"] {
            background: linear-gradient(180deg, rgba(156, 39, 176, 0.55) 0%, rgba(156, 39, 176, 0.40) 100%) !important;
        }

        .ocr-highlight[data-term-index="4"] {
            background: linear-gradient(180deg, rgba(244, 67, 54, 0.55) 0%, rgba(244, 67, 54, 0.40) 100%) !important;
        }

        /* Fallback para índice >= 5 */
        /* Lista discreta de códigos resaltados sin su "-N" final */
        .nota-sin-sufijo {
            margin-top: 8px; padding: 6px 8px; border-radius: 6px;
            background: #f8fafc; border: 1px solid #e2e8f0; color: #475569; font-size: 0.85em;
        }
        .nota-sin-sufijo summary { cursor: pointer; }
        .nota-sin-sufijo ul { margin: 6px 0 4px 18px; padding: 0; }
        .nota-sin-sufijo li { margin: 2px 0; }
        .nota-sin-sufijo .nota-pie { font-size: 0.9em; color: #64748b; }

        /* Encontrado sin el "-N" final de la lista (1980-1 → 1980): borde punteado */
        .ocr-highlight.hl-sin-sufijo {
            outline: 2px dashed #b45309;
        }

        .ocr-highlight:not([data-term-index]) {
            background: linear-gradient(180deg, rgba(85, 140, 45, 0.50) 0%, rgba(85, 140, 45, 0.35) 100%) !important;
        }

        @keyframes highlightFadeIn {
            from {
                opacity: 0;
                transform: scale(1.05);
            }

            to {
                opacity: 1;
                transform: scale(1);
            }
        }

        /* --- UI COMPONENTS --- */
        .page-number {
            text-align: center;
            font-size: 0.875rem;
            color: var(--text-muted);
            margin-top: 0.5rem;
        }

        .doc-info {
            font-size: 0.875rem;
            color: var(--text-secondary);
            margin-bottom: 1rem;
        }

        .search-form textarea {
            width: 100%;
            border-radius: 6px;
            border: 1px solid #d1d5db;
            padding: 0.5rem;
            font-family: monospace;
            font-size: 0.85rem;
            resize: vertical;
            background-color: #fff;
        }

        .btn-print {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.8rem;
            background: var(--accent-primary);
            color: white;
            border: none;
            border-radius: var(--radius-md);
            font-weight: 600;
            cursor: pointer;
            margin-bottom: 0.75rem;
        }

        .btn-print:hover {
            background: var(--accent-primary-hover);
        }

        .voraz-navigation {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 15px;
            padding: 10px;
            background: #f8f9fa;
            border-bottom: 2px solid #667eea;
            margin-bottom: 15px;
            border-radius: var(--radius-md);
        }

        .nav-btn {
            padding: 8px 16px;
            background: #667eea;
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: bold;
        }

        /* --- PRINT MODAL --- */
        .print-modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.7);
            z-index: 10000;
            align-items: center;
            justify-content: center;
        }

        .print-modal.active {
            display: flex;
        }

        .print-modal-content {
            background: white;
            padding: 2rem;
            border-radius: 12px;
            max-width: 400px;
            width: 90%;
            text-align: center;
        }

        .print-modal-buttons {
            display: flex;
            gap: 10px;
            justify-content: center;
            margin-top: 1.5rem;
        }

        @media print {

            /* Reset de márgenes del navegador */
            @page {
                margin: 0 !important;
                size: auto;
            }

            /* ELIMINACIÓN DEL CÍRCULO (SPINNER) Y UI: 
               Se oculta explícitamente el spinner y la interfaz para evitar basura visual */
            nav,
            .main-header,
            .sidebar,
            .viewer-sidebar,
            .app-footer,
            .print-modal,
            .page-number,
            .voraz-navigation,
            .doc-info,
            #simpleStatus,
            .search-form,
            .btn-print,
            .btn-secondary,
            .loading-pages,
            .loading-placeholder,
            .spinner {
                display: none !important;
                height: 0 !important;
                visibility: hidden !important;
            }

            /* FLUJO CONTINUO: Evita que contenedores con altura mínima generen hojas blancas */
            body,
            html,
            .dashboard-container,
            .main-content,
            .page-content,
            .viewer-container,
            .viewer-main,
            #pdfContainer {
                display: block !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                height: auto !important;
                overflow: visible !important;
                position: static !important;
                background: white !important;
            }

            /* SOLUCIÓN A HOJAS BLANCAS INTERMEDIAS: 
               Solo se imprimen las páginas que JavaScript ya renderizó con éxito */
            .page-outer-wrapper.print-hide {
                display: none !important;
                height: 0 !important;
                overflow: hidden !important;
            }

            .pdf-page-wrapper:not([data-rendered="true"]) {
                display: none !important;
            }

            .page-outer-wrapper {
                display: block !important;
                position: relative !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                page-break-after: always !important;
                break-after: page !important;
                color: transparent !important;
                font-size: 0 !important;
            }

            .page-outer-wrapper:last-child {
                page-break-after: avoid !important;
            }

            .pdf-page-wrapper {
                margin: 0 auto !important;
                box-shadow: none !important;
                border: none !important;
                page-break-inside: avoid !important;
            }

            canvas {
                width: 100% !important;
                height: auto !important;
                display: block !important;
            }

            /* PRESERVAR RESALTADOS EN IMPRESIÓN */
            .text-layer {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .highlight-hit,
            .highlight-context {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
        }

        .page-outer-wrapper {
            margin-bottom: 2rem;
        }

        /* SPINNER MINI (Blue and more visible) */
        .spinner-mini {
            display: inline-block;
            width: 24px;
            height: 24px;
            border: 3px solid rgba(255, 255, 255, 0.3);
            border-radius: 50%;
            border-top-color: #ffffff;
            animation: spin 1s ease-in-out infinite;
            margin-right: 10px;
            vertical-align: middle;
        }

        .scanning-status-box {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: white;
            padding: 12px;
            border-radius: 8px;
            box-shadow: 0 4px 6px -1px rgba(59, 130, 246, 0.5);
            font-weight: 500;
            display: flex;
            align-items: center;
            margin-bottom: 10px;
            animation: pulse-blue 2s infinite;
        }

        @keyframes pulse-blue {
            0% {
                box-shadow: 0 0 0 0 rgba(59, 130, 246, 0.7);
            }

            70% {
                box-shadow: 0 0 0 6px rgba(59, 130, 246, 0);
            }

            100% {
                box-shadow: 0 0 0 0 rgba(59, 130, 246, 0);
            }
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }
    </style>
</head>

<body>
    <div class="dashboard-container">
        <?php include __DIR__ . '/../../includes/sidebar.php'; ?>

        <main class="main-content">
            <?php include __DIR__ . '/../../includes/header.php'; ?>

            <div class="page-content">
                <div class="viewer-container">
                    <div class="viewer-sidebar">

                        <?php if ($mode === 'voraz_multi'): ?>
                            <div class="voraz-navigation">
                                <button onclick="navigateVorazDoc(-1)" class="nav-btn">◀</button>
                                <span id="doc-counter">Doc <span id="current-doc">1</span>/<?= $totalDocs ?></span>
                                <button onclick="navigateVorazDoc(1)" class="nav-btn">▶</button>
                            </div>
                        <?php endif; ?>

                        <?php if ($mode === 'unified'): ?>
                            <div style="margin-bottom:1rem; text-align:center;">
                                <a href="<?= htmlspecialchars($pdfDescarga) ?>" download class="btn btn-secondary"
                                    style="width:100%;">📥 Descargar Unificado</a>
                            </div>
                        <?php endif; ?>

                        <h3>📄 Documento</h3>
                        <div class="doc-info">
                            <p><strong>Número:</strong> <?= htmlspecialchars($document['numero']) ?></p>
                            <p><strong>Tipo:</strong> <?= strtoupper($document['tipo']) ?></p>
                        </div>

                        <div class="search-form">
                            <form method="GET">
                                <input type="hidden" name="doc" value="<?= $documentId ?>">

                                <input type="hidden" name="codes" value="<?= htmlspecialchars($codesInputStr) ?>">

                                <?php if (isset($_GET['voraz_mode'])): ?>
                                    <input type="hidden" name="voraz_mode" value="true">
                                <?php endif; ?>
                                <?php if (isset($_GET['strict_mode'])): ?>
                                    <input type="hidden" name="strict_mode"
                                        value="<?= htmlspecialchars($_GET['strict_mode']) ?>">
                                <?php endif; ?>
                                <?php if (isset($_GET['file'])): ?>
                                    <input type="hidden" name="file" value="<?= htmlspecialchars($_GET['file']) ?>">
                                <?php endif; ?>

                                <label
                                    style="font-size:0.85rem; font-weight:600; margin-bottom:5px; display:block;">Lista
                                    de Búsqueda (Editable):</label>
                                <textarea name="term" rows="8"
                                    placeholder="Escribe códigos aquí..."><?= htmlspecialchars(implode("\n", $termsToHighlight)) ?></textarea>

                                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 0.5rem;">
                                    🔄 Actualizar / Buscar
                                </button>
                            </form>
                        </div>

                        <div id="simpleStatus" style="margin-top:15px;"></div>

                        <hr style="margin: 1.5rem 0; border-top:1px solid #eee;">

                        <button class="btn-print" onclick="printCleanDocument()">🖨️ Imprimir PDF</button>
                        <a href="<?= htmlspecialchars($pdfDescarga) ?>" download class="btn btn-secondary"
                            style="width: 100%; text-align: center; display:block; padding:0.8rem;">
                            📥 Descargar PDF
                        </a>
                    </div>

                    <div class="viewer-main">
                        <div id="pdfContainer" class="pdf-container">
                            <div class="loading-pages" style="text-align:center; padding:3rem;">
                                <div class="spinner"></div>
                                <p style="color:#6b7280; margin-top:10px;">Cargando documento inteligente...</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php include __DIR__ . '/../../includes/footer.php'; ?>
        </main>
    </div>


    <!-- Modal de impresión eliminado - ahora se usa impresión directa -->

    <script>
        // Configuración PDF.js
        pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdfjs/pdf.worker.min.js';

        // --- VARS GLOBALES ---
        const viewerMode = '<?= $mode ?>';
        const isStrictMode = <?= $strictMode ? 'true' : 'false' ?>;

        // Listas limpias para JS
        const hits = <?= json_encode(array_values($hits)) ?>.map(String).map(s => s.trim()).filter(s => s.length > 0);
        const context = <?= json_encode(array_values($context)) ?>.map(String).map(s => s.trim()).filter(s => s.length > 0);

        const pdfUrl = '<?= addslashes($pdfUrl) ?>';
        const docIdForOcr = <?= $docIdForOcr ?>;
        const fileForOcr = '<?= addslashes($relativePath) ?>';
        const container = document.getElementById('pdfContainer');
        // Tamaño de la hoja: 1.5 como máximo, pero nunca más ancha que el espacio
        // disponible (antes en el celular la hoja se salía por los dos lados y la
        // parte izquierda no se podía ver). Se calcula al abrir el PDF.
        const MAX_SCALE = 1.5;
        let scale = MAX_SCALE;
        let pdfDoc = null;

        // Scroll al primer resaltado (una sola vez)
        let hasScrollToMark = false;

        // LOCK: Páginas actualmente en proceso de renderizado (evitar duplicados)
        const pagesBeingRendered = new Set();

        const allTerms = [...hits, ...context];

        // ============================================
        // RESALTADO v3: texto del PDF primero, OCR solo para páginas escaneadas
        // ============================================
        // La mayoría de PDFs traen capa de texto: PDF.js la lee en el navegador
        // en milisegundos (sin servidor). Solo las páginas con menos de
        // MIN_TEXT_CHARS caracteres se consideran escaneadas y van a OCR.
        // Mismo umbral que OCR_HL_MIN_TEXT_CHARS en helpers/ocr_highlight.php.
        const MIN_TEXT_CHARS = 150;
        const SERVER_CONCURRENCY = 4;

        const highlightCache = new Map(); // pageNum -> Promise<resultado>
        const ocrAbortController = new AbortController(); // Para cancelar al salir
        const textPages = new Set();      // Páginas resueltas con la capa de texto
        const measureCtx = document.createElement('canvas').getContext('2d');
        const termIndexMap = new Map();
        allTerms.forEach((t, idx) => {
            if (!termIndexMap.has(t.toLowerCase())) termIndexMap.set(t.toLowerCase(), idx);
        });

        const sleep = ms => new Promise(r => setTimeout(r, ms));

        // ── Comparación de códigos (misma regla que code_match_key y ocr_hl_key) ──
        // Sin mayúsculas, tildes ni separadores (espacio, guion, punto, coma...).
        const KT_SEP_RE = /[\s\-.,;:_\/ ]/;
        const ktNormChar = ch => ch.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
        const ktKeyOf = str => { let o = ''; for (const ch of String(str)) if (!KT_SEP_RE.test(ch)) o += ktNormChar(ch); return o; };
        // "1980-1" → "1980", "NO.2519A-5" → "NO.2519A": el "-N" final de la lista
        // suele ser número de ítem/copia que el PDF no trae. Solo 1-2 cifras y la
        // base debe tener al menos 3 letras/números ("BL-12" no se recorta).
        // Misma regla que ocr_hl_base_sin_sufijo() en helpers/ocr_highlight.php.
        function ktBaseSinSufijo(term) {
            const m = String(term).trim().match(/^(.*[\p{L}\p{N}])\s*-\s*\d{1,2}$/u);
            if (!m) return null;
            return ktKeyOf(m[1]).length >= 3 ? m[1].trim() : null;
        }
        // "1523H-1" → "1523": en las declaraciones muchas referencias se imprimen solo con
        // los números ("Ref: 1523.////") y la letra final (H, G, B...) es del inventario.
        // Solo se usa si no se encontró ni el código exacto ni su base con la letra.
        // Misma regla que ocr_hl_base_digitos() (servidor/OCR).
        function ktBaseDigitos(term) {
            const base = ktBaseSinSufijo(term) || String(term).trim();
            const m = base && base.match(/^(\d{3,})\s*-?\s*[A-Za-z]{1,3}$/);
            return m ? m[1] : null;
        }
        // Bordes del código: no puede ir pegado a otra letra/número ("11251" no es
        // "1251") ni ser parte de una cifra con puntos ("1.251.000" no es "1251").
        function ktEdgeOk(tc, [idx, k], dir, termEdge) {
            const s = tc.items[idx].str || '';
            let j = k + dir, skipped = 0;
            while (j >= 0 && j < s.length && /[.,]/.test(s[j])) { j += dir; skipped++; }
            if (j < 0 || j >= s.length) return true;
            const ch = s[j];
            if (!/[\p{L}\p{N}]/u.test(ch)) return true;
            return skipped > 0 && !(/\p{N}/u.test(ch) && /\p{N}/u.test(termEdge));
        }
        // Si después de la base viene "-<cifra>" devuelve ese texto ("-2"), si no ''.
        // Ya NO descarta la coincidencia: se resalta igual y se avisa (la base está en el documento).
        function ktSufijoSiguiente(tc, [idx, k]) {
            let rest = (tc.items[idx].str || '').slice(k + 1);
            if (!rest.trim()) rest += ((tc.items[idx + 1] || {}).str || '') + ((tc.items[idx + 2] || {}).str || '');
            const m = rest.match(/^\s*-\s*(\d+)/);
            return m ? '-' + m[1] : '';
        }


        // Limita peticiones simultáneas al servidor (el OCR es costoso)
        function createLimiter(max) {
            let active = 0;
            const queue = [];
            const next = () => {
                if (active >= max || queue.length === 0) return;
                active++;
                const { fn, resolve, reject } = queue.shift();
                fn().then(resolve, reject).finally(() => { active--; next(); });
            };
            return fn => new Promise((resolve, reject) => { queue.push({ fn, resolve, reject }); next(); });
        }
        const serverLimit = createLimiter(SERVER_CONCURRENCY);

        // Única puerta de entrada para obtener los resaltados de una página
        function getHighlightsForPage(pageNum) {
            if (!highlightCache.has(pageNum)) {
                const promise = computeHighlights(pageNum).catch(e => {
                    highlightCache.delete(pageNum);
                    throw e;
                });
                highlightCache.set(pageNum, promise);
            }
            return highlightCache.get(pageNum);
        }

        async function computeHighlights(pageNum) {
            const textResult = await findInTextLayer(pageNum, allTerms);
            if (textResult.textChars >= MIN_TEXT_CHARS) {
                textPages.add(pageNum);
                return textResult;
            }
            // Página escaneada → OCR en servidor
            return fetchServerHighlights(pageNum, allTerms, false);
        }

        // Busca los términos en la capa de texto de PDF.js.
        // Coordenadas en puntos PDF (escala 1) → mismo formato que el servidor.
        async function findInTextLayer(pageNum, terms) {
            const page = await pdfDoc.getPage(pageNum);
            const vp = page.getViewport({ scale: 1 });
            const tc = await page.getTextContent();

            // Texto continuo SIN separadores + mapa carácter → (item, posición).
            // Misma regla que el visor público y code_match_key(): "BL-1258"
            // también resalta "BL1258". Los saltos de línea se unen, así un
            // código partido al final de línea ("M:" + "8278") se encuentra.
            let stream = '';
            const map = [];
            let textChars = 0;
            tc.items.forEach((item, idx) => {
                const s = item.str || '';
                for (let k = 0; k < s.length; k++) {
                    const ch = s[k];
                    if (/\s/.test(ch)) continue;
                    textChars++;
                    if (KT_SEP_RE.test(ch)) continue;
                    for (const c of ktNormChar(ch)) { stream += c; map.push([idx, k]); }
                }
            });

            const highlights = [];
            const matches = [];
            // Busca una clave en la hoja; devuelve cuántas veces la encontró.
            // via = texto con el que se encontró cuando no es el término exacto.
            const scan = (key, term, via) => {
                // 1) todas las apariciones válidas (con bordes); 2) con via, si alguna no va
                // seguida de otro "-N" se usan solo esas; si todas van seguidas de uno, se
                // resaltan igual (la base SÍ está en el documento) y se avisa cuál figura.
                let from = 0, pos;
                let cands = [];
                while ((pos = stream.indexOf(key, from)) !== -1) {
                    from = pos + key.length;
                    const end = map[pos + key.length - 1];
                    if (!ktEdgeOk(tc, map[pos], -1, key[0]) || !ktEdgeOk(tc, end, 1, key[key.length - 1])) continue;
                    cands.push({ pos, otro: via ? ktSufijoSiguiente(tc, end) : '' });
                }
                if (via && cands.some(c => !c.otro)) cands = cands.filter(c => !c.otro);
                for (const { pos, otro } of cands) {
                    const segments = [];
                    for (let c = pos; c < pos + key.length; c++) {
                        const [idx, k] = map[c];
                        const last = segments[segments.length - 1];
                        if (last && last.idx === idx) last.end = k + 1;
                        else segments.push({ idx, start: k, end: k + 1 });
                    }
                    const matchNum = matches.length;
                    for (const seg of segments) {
                        const box = itemSubstringBox(tc, tc.items[seg.idx], seg.start, seg.end, vp);
                        if (box) highlights.push({ ...box, term, match: matchNum, via: via || undefined, otro: otro || undefined });
                    }
                    matches.push(via ? { term, via, otro: otro || undefined } : { term });
                }
                return cands.length;
            };
            for (const term of terms) {
                const key = ktKeyOf(term);
                if (!key) continue;
                if (scan(key, term, null) > 0) continue;
                // No está tal cual: probar sin el "-N" final ("1980-1" → "1980")
                const base = ktBaseSinSufijo(term);
                if (base && scan(ktKeyOf(base), term, base) > 0) continue;
                // Tampoco con la letra ("1523H-1" → "1523")
                const dig = ktBaseDigitos(term);
                if (dig) scan(ktKeyOf(dig), term, dig);
            }

            return {
                success: true,
                source: 'text',
                textChars,
                matches,
                match_count: matches.length,
                highlights,
                image_width: vp.width,
                image_height: vp.height
            };
        }

        // Caja (en puntos) de item.str[start:end], proporcional al ancho medido con su fuente
        function itemSubstringBox(tc, item, start, end, vp) {
            const tx = pdfjsLib.Util.transform(vp.transform, item.transform);
            const fontHeight = Math.hypot(tx[2], tx[3]);
            if (!fontHeight || !item.width) return null;
            const style = tc.styles[item.fontName] || {};
            const ascent = style.ascent ? style.ascent : (style.descent ? 1 + style.descent : 0.8);
            const itemWidth = item.width * vp.scale;

            const s = item.str;
            measureCtx.font = `100px ${style.fontFamily || 'sans-serif'}`;
            const full = measureCtx.measureText(s).width || s.length;
            const pre = start > 0 ? measureCtx.measureText(s.slice(0, start)).width : 0;
            const sub = measureCtx.measureText(s.slice(start, end)).width;

            return {
                x: tx[4] + itemWidth * (pre / full),
                y: tx[5] - fontHeight * ascent,
                w: Math.max(itemWidth * (sub / full), 2),
                h: fontHeight
            };
        }

        // Petición al servidor (OCR). Reintenta si el servidor está ocupado o limita (429).
        function fetchServerHighlights(pageNum, terms, forceOcr) {
            return serverLimit(async () => {
                const params = new URLSearchParams({ doc: docIdForOcr, page: pageNum, terms: terms.join(',') });
                if (docIdForOcr === 0 && fileForOcr) params.set('file', fileForOcr);
                if (forceOcr) params.set('force_ocr', '1');

                for (let attempt = 0; attempt < 4; attempt++) {
                    let resp;
                    try {
                        resp = await fetch(`ocr_text.php?${params}`, { signal: ocrAbortController.signal });
                    } catch (e) {
                        if (e.name === 'AbortError') return null; // Salió de la página
                        throw e;
                    }
                    if (resp.status === 429) {
                        const wait = parseInt(resp.headers.get('Retry-After'), 10) || 5;
                        await sleep(Math.min(wait, 60) * 1000);
                        continue;
                    }
                    const result = await resp.json();
                    if (!result.success && attempt < 3) {
                        await sleep(1500 * (attempt + 1));
                        continue;
                    }
                    return result;
                }
                return { success: false, error: 'Servidor ocupado' };
            });
        }

        // Cancelar TODAS las peticiones al servidor al salir de la página
        window.addEventListener('beforeunload', () => {
            ocrAbortController.abort();
        });
        // ============================================

        // --- VORAZ NAV ---
        let vorazData = JSON.parse(sessionStorage.getItem('voraz_viewer_data') || 'null');
        let currentDocIndex = vorazData ? (vorazData.currentIndex || 0) : 0;
        if (vorazData && document.getElementById('current-doc')) {
            document.getElementById('current-doc').textContent = currentDocIndex + 1;
        }

        function navigateVorazDoc(dir) {
            if (!vorazData) return;
            const newIndex = currentDocIndex + dir;
            if (newIndex >= 0 && newIndex < vorazData.documents.length) {
                vorazData.currentIndex = newIndex;
                sessionStorage.setItem('voraz_viewer_data', JSON.stringify(vorazData));
                const doc = vorazData.documents[newIndex];
                const p = new URLSearchParams(window.location.search);
                if (doc.id) p.set('doc', doc.id);
                if (doc.ruta_archivo) p.set('file', doc.ruta_archivo);
                window.location.search = p.toString();
            }
        }

        // --- CARGA DEL PDF ---
        let pageObserver = null;

        async function loadPDF() {
            try {
                pdfDoc = await pdfjsLib.getDocument(pdfUrl).promise;
                const numPages = pdfDoc.numPages;
                container.innerHTML = '';

                // Esqueletos con el tamaño real de la página 1 (evita saltos de scroll)
                const firstPage = await pdfDoc.getPage(1);
                const vp1 = firstPage.getViewport({ scale: 1 });
                const disponible = (container.clientWidth || window.innerWidth) - 4;
                scale = Math.max(0.3, Math.min(MAX_SCALE, disponible / vp1.width));
                const baseViewport = firstPage.getViewport({ scale });
                for (let i = 1; i <= numPages; i++) createPagePlaceholder(i, baseViewport);

                // Configurar Lazy Load
                pageObserver = new IntersectionObserver((entries) => {
                    entries.forEach(entry => {
                        if (entry.isIntersecting && !entry.target.dataset.rendered) {
                            entry.target.dataset.rendered = 'true';
                            renderPage(parseInt(entry.target.dataset.pageNum), entry.target);
                        }
                    });
                }, { root: null, rootMargin: '1200px', threshold: 0.05 });

                document.querySelectorAll('.pdf-page-wrapper').forEach(el => pageObserver.observe(el));

                // Página 1 inmediata
                const p1 = document.getElementById('page-1');
                if (p1) { p1.dataset.rendered = 'true'; renderPage(1, p1); }

                // RADAR: arranca cuando la página 1 ya tiene su búsqueda en marcha.
                // El worker de PDF.js es uno solo y atiende en orden: si el radar
                // encola todo primero, el resaltado de lo visible espera detrás.
                const firstSearch = allTerms.length > 0 ? getHighlightsForPage(1).catch(() => null) : Promise.resolve();
                firstSearch.then(() => scanAllPagesForSummary());

            } catch (err) {
                console.error("Error loadPDF:", err);
                container.innerHTML = `<p style='color:red; padding:20px;'>Error: ${err.message}</p>`;
            }
        }

        // --- RADAR DE FONDO (ESCANEO PROGRESIVO) ---
        let scanState = null;

        async function scanAllPagesForSummary() {
            const statusDiv = document.getElementById('simpleStatus');
            if (!statusDiv) return;

            if (allTerms.length === 0) {
                statusDiv.innerHTML = ''; return;
            }

            const totalPages = pdfDoc.numPages;
            const pagesWithMatches = new Set();
            const foundTermsSet = new Set();
            let pagesScanned = 0;
            let firstMatchHandled = false;
            // Términos que NO están exactos y se resaltaron sin el "-N" final:
            // término → { via: como aparece en el PDF, pages: hojas }
            const viaTerms = new Map();
            const exactTerms = new Set();
            scanState = { pagesWithMatches, foundTermsSet, totalPages, viaTerms, exactTerms };

            const renderStatus = (isComplete) => updateScanStatus(isComplete, pagesScanned);

            const processPage = async (i) => {
                try {
                    const result = await getHighlightsForPage(i);
                    if (result && result.success && result.match_count > 0) {
                        (result.matches || []).forEach(m => {
                            foundTermsSet.add(m.term);
                            anotarVia(m, i);
                        });
                        pagesWithMatches.add(i);

                        const wrapper = document.getElementById('page-' + i);
                        if (wrapper && wrapper.querySelector('canvas')) {
                            paintHighlights(wrapper, i, result);
                        } else if (wrapper && !firstMatchHandled && !hasScrollToMark) {
                            // Llevar la vista a la primera hoja con coincidencias:
                            // el lazy load la renderiza y paintHighlights centra el resaltado
                            wrapper.scrollIntoView({ block: 'start' });
                        }
                        firstMatchHandled = true;
                    }
                } catch (e) {
                    console.warn(`⚠ Error en página ${i}, continuando...`, e);
                } finally {
                    pagesScanned++;
                    renderStatus(false);
                }
            };

            // Cola en orden de página con varios trabajadores: el texto se resuelve
            // al instante y las páginas escaneadas no frenan a las demás
            let nextPage = 1;
            const worker = async () => {
                while (nextPage <= totalPages) {
                    await processPage(nextPage++);
                }
            };
            // 3 bastan: el worker de PDF.js procesa uno a la vez; más solo
            // retrasa las páginas que el usuario está mirando
            await Promise.all(Array.from({ length: Math.min(3, totalPages) }, worker));

            renderStatus(true);
        }

        // Anota si un término se encontró exacto o solo sin su "-N" final
        function anotarVia(m, pageNum) {
            if (!scanState) return;
            if (!m.via) { scanState.exactTerms.add(m.term); return; }
            const v = scanState.viaTerms.get(m.term) || { via: m.via, pages: new Set(), otros: new Set() };
            v.pages.add(pageNum);
            if (m.otro) v.otros.add(m.via + m.otro);
            scanState.viaTerms.set(m.term, v);
        }

        // Regla del usuario: "1514-1", "1514-2", "1514-3"... comparten la base "1514".
        // Si alguno de ellos (o la base sola) se encontró y quedó marcado en el PDF, los
        // demás NO van en "Faltan": quedan como "cubiertos" por esa base.
        // Devuelve { faltan: [términos], cubiertos: Map término → término hermano hallado }.
        function clasificarTerminos() {
            const { foundTermsSet } = scanState;
            const claveGrupo = t => ktKeyOf(ktBaseSinSufijo(t) || t);
            const hallado = new Map(); // clave de la base → un término hallado
            foundTermsSet.forEach(t => { const k = claveGrupo(t); if (!hallado.has(k)) hallado.set(k, t); });
            const faltan = [], cubiertos = new Map();
            allTerms.forEach(t => {
                if (foundTermsSet.has(t)) return;
                const hermano = hallado.get(claveGrupo(t));
                if (hermano) cubiertos.set(t, hermano); else faltan.push(t);
            });
            return { faltan, cubiertos };
        }

        function updateScanStatus(isComplete, pagesScanned) {
            const statusDiv = document.getElementById('simpleStatus');
            if (!statusDiv || !scanState) return;
            const { pagesWithMatches, foundTermsSet, totalPages, viaTerms, exactTerms } = scanState;
            const pages = [...pagesWithMatches].sort((a, b) => a - b);
            const escHtml = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            // Encontrados SOLO sin el "-N" final: lista discreta (plegable) para que
            // quede claro que el código exacto no está y qué se resaltó en su lugar
            const soloVia = [...viaTerms].filter(([t]) => !exactTerms.has(t));
            // Abierta al principio; si el usuario la cerró, se respeta al redibujar
            const notaPrev = statusDiv.querySelector('.nota-sin-sufijo');
            const notaAbierta = notaPrev ? notaPrev.open : true;
            const viaHtml = soloVia.length > 0
                ? `<details class="nota-sin-sufijo"${notaAbierta ? ' open' : ''}>
                    <summary>ℹ️ ${soloVia.length} código${soloVia.length > 1 ? 's' : ''} no está${soloVia.length > 1 ? 'n' : ''} exacto${soloVia.length > 1 ? 's' : ''}: se resaltó sin el número final o la letra</summary>
                    <ul>${soloVia.map(([t, v]) => `<li><b>${escHtml(t)}</b> no aparece así; se resaltó <b>${escHtml(v.via)}</b> (hoja${v.pages.size > 1 ? 's' : ''} ${[...v.pages].sort((x, y) => x - y).join(', ')})${v.otros.size ? ` · en el PDF figura como ${[...v.otros].map(escHtml).join(', ')}` : ''}</li>`).join('')}</ul>
                    <div class="nota-pie">Borde punteado en el PDF. Revisa que sea el ítem correcto.</div>
                </details>`
                : '';
            const nExactos = foundTermsSet.size - soloVia.length;
            const { faltan: missingTerms, cubiertos } = clasificarTerminos();
            const cubiertosHtml = cubiertos.size > 0
                ? `<details class="nota-sin-sufijo"${notaAbierta ? ' open' : ''}>
                    <summary>ℹ️ ${cubiertos.size} código${cubiertos.size > 1 ? 's' : ''} sin resaltado propio, pero su base sí está marcada</summary>
                    <ul>${[...cubiertos].map(([t, h]) => `<li><b>${escHtml(t)}</b> · base marcada vía <b>${escHtml(h)}</b></li>`).join('')}</ul>
                </details>`
                : '';
            const pct = Math.round((pagesScanned / totalPages) * 100);
            let html = '';

            if (!isComplete) {
                html += `<div class="scanning-status-box">
                    <div style="flex:1;">
                        <div style="display:flex; justify-content:space-between; margin-bottom:6px;">
                            <span><span class="spinner-mini"></span> Escaneando...</span>
                            <span style="font-size:12px;">${pagesScanned}/${totalPages} (${pct}%)</span>
                        </div>
                        <div style="background:rgba(255,255,255,0.3); border-radius:4px; height:6px; overflow:hidden;">
                            <div style="background:white; height:100%; width:${pct}%; border-radius:4px; transition:width 0.3s ease;"></div>
                        </div>
                    </div>
                </div>`;
                if (pages.length > 0) {
                    html += `<div style="background:#dcfce7; color:#166534; padding:8px; border-radius:6px; font-size:0.9em; margin-bottom:5px;">
                        ✅ Encontrado en hojas: ${pages.join(', ')}
                    </div>`;
                }
            } else if (missingTerms.length === 0) {
                html = `<div style="background:#dcfce7; color:#166534; padding:10px; border-radius:6px; font-size:0.9em;">
                    ✅ <strong>Completo:</strong> ${soloVia.length === 0 && cubiertos.size === 0
                        ? `Todo encontrado (${foundTermsSet.size} término${foundTermsSet.size > 1 ? 's' : ''}).`
                        : [
                            `${nExactos} exacto${nExactos !== 1 ? 's' : ''}`,
                            soloVia.length ? `${soloVia.length} sin el número final o la letra` : '',
                            cubiertos.size ? `${cubiertos.size} cubierto${cubiertos.size > 1 ? 's' : ''} por su base` : ''
                          ].filter(Boolean).join(', ') + '.'}
                </div>
                <div style="margin-top:8px; background:#eff6ff; color:#1e40af; padding:8px; border-radius:6px; font-size:0.9em;">
                    📄 Resaltado en hojas: ${pages.join(', ')}
                </div>`;
            } else {
                if (pages.length > 0) {
                    html += `<div style="background:#dcfce7; color:#166534; padding:8px; border-radius:6px; font-size:0.9em; margin-bottom:5px;">
                        ✅ Encontrado en hojas: ${pages.join(', ')}
                    </div>`;
                }
                html += `<div style="background:#fee2e2; color:#991b1b; padding:8px; border-radius:6px; font-size:0.9em;">
                    ⚠️ Faltan: ${missingTerms.join(', ')}
                </div>`;
                // Los PDFs digitales pueden tener códigos dentro de imágenes:
                // ofrecer OCR solo para lo que falta y solo en las hojas de texto
                if (textPages.size > 0) {
                    html += `<button type="button" id="btnDeepOcr" class="btn btn-secondary" style="width:100%; margin-top:8px;"
                        onclick="deepOcrMissing()">🔍 Buscar faltantes con OCR (más lento)</button>`;
                }
            }

            statusDiv.innerHTML = html + viaHtml + cubiertosHtml;
        }

        // OCR profundo: solo términos faltantes, solo en hojas que se resolvieron por texto
        async function deepOcrMissing() {
            if (!scanState) return;
            const { pagesWithMatches, foundTermsSet } = scanState;
            const missing = clasificarTerminos().faltan;
            const pages = [...textPages].sort((a, b) => a - b);
            if (missing.length === 0 || pages.length === 0) return;

            const btn = document.getElementById('btnDeepOcr');
            let done = 0;
            const setBtn = () => { if (btn) { btn.disabled = true; btn.textContent = `⏳ OCR ${done}/${pages.length} hojas...`; } };
            setBtn();

            await Promise.all(pages.map(async (pageNum) => {
                try {
                    const ocr = await fetchServerHighlights(pageNum, missing, true);
                    if (ocr && ocr.success && ocr.match_count > 0 && ocr.image_width > 0) {
                        const base = await getHighlightsForPage(pageNum);
                        // Llevar las cajas OCR (píxeles) a la escala del resultado base
                        const sx = base.image_width / ocr.image_width;
                        const sy = base.image_height / ocr.image_height;
                        const merged = {
                            ...base,
                            matches: [...base.matches, ...ocr.matches],
                            match_count: base.match_count + ocr.match_count,
                            highlights: [...base.highlights, ...ocr.highlights.map(h => ({
                                x: h.x * sx, y: h.y * sy, w: h.w * sx, h: h.h * sy, term: h.term, via: h.via, otro: h.otro
                            }))]
                        };
                        highlightCache.set(pageNum, Promise.resolve(merged));
                        ocr.matches.forEach(m => {
                            foundTermsSet.add(m.term);
                            anotarVia(m, pageNum);
                        });
                        pagesWithMatches.add(pageNum);
                        const wrapper = document.getElementById('page-' + pageNum);
                        if (wrapper && wrapper.querySelector('canvas')) paintHighlights(wrapper, pageNum, merged);
                    }
                } catch (e) {
                    console.warn(`OCR profundo error en página ${pageNum}:`, e);
                }
                done++;
                setBtn();
            }));

            textPages.clear(); // Ya se pasó OCR: no volver a ofrecerlo
            updateScanStatus(true, scanState.totalPages);
        }

        // --- RENDERIZADO VISUAL ---
        function createPagePlaceholder(pageNum, viewport) {
            const div = document.createElement('div');
            div.className = "page-outer-wrapper print-hide"; // Hidden by default for print
            div.innerHTML = `
                <div id="page-${pageNum}" class="pdf-page-wrapper" data-page-num="${pageNum}" style="width:${viewport.width}px; height:${viewport.height}px; display:flex; align-items:center; justify-content:center;">
                    <span class="loading-placeholder" style="color:#566579;">Cargando pág ${pageNum}...</span>
                </div>
                <div class="page-number">Página ${pageNum}</div>
            `;
            container.appendChild(div);
        }

        async function renderPage(pageNum, wrapper) {
            // LOCK: Evitar renders duplicados de la misma página
            if (pagesBeingRendered.has(pageNum)) return;
            pagesBeingRendered.add(pageNum);

            try {
                // Pedir la búsqueda ANTES de dibujar: queda primera en la cola del worker
                const highlightsPromise = allTerms.length > 0
                    ? getHighlightsForPage(pageNum).catch(e => { console.warn('Highlight error:', e); return null; })
                    : null;

                const page = await pdfDoc.getPage(pageNum);
                const viewport = page.getViewport({ scale });

                wrapper.innerHTML = '';
                wrapper.style.display = 'block';
                wrapper.style.width = viewport.width + 'px';
                wrapper.style.height = viewport.height + 'px';

                // 1. Canvas — renderizar PDF visualmente. Pantallas de alta densidad
                // (celulares, Retina): canvas × DPR para que el texto se vea nítido y
                // se pueda ampliar con los dedos (máx. ×3 para no gastar memoria).
                const dpr = Math.min(window.devicePixelRatio || 1, 3);
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                canvas.width = Math.round(viewport.width * dpr);
                canvas.height = Math.round(viewport.height * dpr);
                canvas.style.width = viewport.width + 'px';
                canvas.style.height = viewport.height + 'px';
                wrapper.appendChild(canvas);

                await page.render({ canvasContext: ctx, viewport: viewport, transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : null }).promise;

                // MARCAR COMO RENDERIZADO (Vital para el CSS de impresión)
                wrapper.setAttribute('data-rendered', 'true');
                wrapper.style.minHeight = "auto";
                wrapper.style.color = "inherit";

                // 2. Resaltados como overlay, sin bloquear la página ya visible
                if (highlightsPromise) {
                    highlightsPromise.then(result => paintHighlights(wrapper, pageNum, result));
                }

            } catch (err) {
                console.error("Render err pg " + pageNum, err);
            } finally {
                pagesBeingRendered.delete(pageNum);
            }
        }

        // Dibuja los rectángulos de resaltado sobre el canvas. Idempotente: reemplaza
        // el overlay anterior, así radar y lazy load pueden llamarla sin duplicar.
        function paintHighlights(wrapper, pageNum, result) {
            if (!result || !result.success || !result.highlights || result.highlights.length === 0) return;
            if (!(result.image_width > 0)) return;
            if (wrapper._hlResult === result) return; // Ya pintado con este resultado
            const canvas = wrapper.querySelector('canvas');
            if (!canvas) return;
            wrapper._hlResult = result;

            wrapper.querySelectorAll('.ocr-highlights-overlay, .hl-badge').forEach(el => el.remove());

            const badge = document.createElement('div');
            badge.className = 'hl-badge';
            badge.style.cssText = `
                position: absolute; top: 10px; right: 10px; z-index: 100;
                background: #166534; color: white; padding: 8px 15px; border-radius: 8px;
                font-family: system-ui, sans-serif; font-size: 13px; font-weight: bold;
                box-shadow: 0 2px 10px rgba(0,0,0,0.2);
            `;
            badge.textContent = `✅ ${result.match_count} encontrado(s)`;
            wrapper.appendChild(badge);

            // Tamaño CSS del canvas (no el físico × DPR)
            const canvasWidth = parseFloat(canvas.style.width) || canvas.width;
            const canvasHeight = parseFloat(canvas.style.height) || canvas.height;
            const scaleX = canvasWidth / result.image_width;
            const scaleY = canvasHeight / result.image_height;

            const overlay = document.createElement('div');
            overlay.className = 'ocr-highlights-overlay';
            overlay.style.cssText = `
                position: absolute; top: 0; left: 0;
                width: ${canvasWidth}px; height: ${canvasHeight}px;
                pointer-events: none; z-index: 5;
            `;

            // Todo en un fragmento: un solo reflow por página
            const frag = document.createDocumentFragment();
            for (const hl of result.highlights) {
                // Padding proporcional al alto de la palabra
                const padX = Math.max(hl.h * 0.15, 1.5);
                const padY = Math.max(hl.h * 0.20, 1.5);
                const termIdx = termIndexMap.get((hl.term || '').toLowerCase()) ?? 0;

                const rect = document.createElement('div');
                rect.className = 'ocr-highlight';
                rect.setAttribute('data-term-index', Math.min(termIdx, 4));
                rect.style.cssText = `
                    position: absolute;
                    left: ${(hl.x - padX) * scaleX}px;
                    top: ${(hl.y - padY) * scaleY}px;
                    width: ${(hl.w + padX * 2) * scaleX}px;
                    height: ${(hl.h + padY * 2) * scaleY}px;
                `;
                rect.title = hl.via ? `${hl.term} (en el PDF: ${hl.via}${hl.otro || ''})` : hl.term;
                if (hl.via) rect.classList.add('hl-sin-sufijo');
                frag.appendChild(rect);
            }
            overlay.appendChild(frag);
            wrapper.appendChild(overlay);

            // Auto-scroll al primer resaltado (una sola vez)
            if (!hasScrollToMark) {
                hasScrollToMark = true;
                const firstMark = overlay.firstElementChild;
                if (firstMark) firstMark.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }

        // --- NUEVA FUNCIÓN DE IMPRESIÓN LIMPIA ---
        async function printCleanDocument() {
            const statusDiv = document.getElementById('simpleStatus');
            const totalPages = pdfDoc ? pdfDoc.numPages : 0;

            if (totalPages === 0) {
                alert('El documento aún no se ha cargado completamente.');
                return;
            }

            // Mostrar progreso
            if (statusDiv) {
                statusDiv.innerHTML = `<div style="background:#fef3c7; color:#92400e; padding:10px; border-radius:6px; font-size:0.9em;">
                    🖨️ <strong>Preparando impresión...</strong> Por favor espera.
                </div>`;
            }

            // Recolectar imágenes de todas las páginas
            const pageImages = [];

            for (let pageNum = 1; pageNum <= totalPages; pageNum++) {
                // Actualizar progreso
                if (statusDiv) {
                    statusDiv.innerHTML = `<div style="background:#fef3c7; color:#92400e; padding:10px; border-radius:6px; font-size:0.9em;">
                        🖨️ <strong>Preparando página ${pageNum} de ${totalPages}...</strong>
                    </div>`;
                }

                try {
                    const page = await pdfDoc.getPage(pageNum);
                    // Escala alta para mejor calidad de impresión
                    const printScale = 2.5;
                    const viewport = page.getViewport({ scale: printScale });

                    // Crear canvas temporal
                    const tempCanvas = document.createElement('canvas');
                    const ctx = tempCanvas.getContext('2d');
                    tempCanvas.width = viewport.width;
                    tempCanvas.height = viewport.height;

                    // Fondo blanco explícito
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, tempCanvas.width, tempCanvas.height);

                    // Renderizar página PDF
                    await page.render({
                        canvasContext: ctx,
                        viewport: viewport,
                        background: 'white'
                    }).promise;

                    // Dibujar resaltados sobre el canvas de impresión
                    if (allTerms.length > 0) {
                        ctx.globalAlpha = 0.45; // Opacidad óptima para impresión
                        ctx.fillStyle = '#558c2d'; // Verde amarillento

                        try {
                            // Reutiliza el cache del radar (texto u OCR)
                            const ocrResult = await getHighlightsForPage(pageNum);

                            if (ocrResult && ocrResult.success && ocrResult.highlights && ocrResult.highlights.length > 0) {
                                const scaleX = tempCanvas.width / ocrResult.image_width;
                                const scaleY = tempCanvas.height / ocrResult.image_height;

                                for (const hl of ocrResult.highlights) {
                                    ctx.fillRect(hl.x * scaleX, hl.y * scaleY, hl.w * scaleX, hl.h * scaleY);
                                }
                            }
                        } catch (ocrErr) {
                            console.warn(`Print OCR error página ${pageNum}:`, ocrErr);
                        }
                        ctx.globalAlpha = 1.0;
                    }

                    // Convertir a imagen PNG de alta calidad
                    pageImages.push({
                        data: tempCanvas.toDataURL('image/png', 1.0),
                        width: viewport.width,
                        height: viewport.height
                    });

                } catch (e) {
                    console.error('Error preparando página', pageNum, e);
                }

                // Pequeña pausa para no bloquear el UI
                await new Promise(r => setTimeout(r, 20));
            }

            // Finalizar preparación
            if (statusDiv) {
                statusDiv.innerHTML = `<div style="background:#d1fae5; color:#065f46; padding:10px; border-radius:6px; font-size:0.9em;">
                    ✅ <strong>${pageImages.length} páginas listas.</strong> Abriendo ventana de impresión...
                </div>`;
            }

            // Crear ventana de impresión completamente limpia
            const printWindow = window.open('', '_blank', 'width=900,height=700');
            if (!printWindow) {
                alert('Por favor permite las ventanas emergentes para imprimir el documento.');
                if (statusDiv) statusDiv.innerHTML = '';
                return;
            }

            // Generar HTML limpio para impresión
            const pagesHTML = pageImages.map((img, i) =>
                `<div class="print-page">
                    <img src="${img.data}" alt="Página ${i + 1}">
                </div>`
            ).join('\n');

            printWindow.document.write(`<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Imprimir - ${document.title || 'Documento PDF'}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        html, body { 
            background: #fff; 
            width: 100%; 
            height: 100%;
        }
        .print-page {
            width: 100%;
            height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #fff;
            overflow: hidden;
        }
        .print-page img {
            max-width: 100%;
            max-height: 100%;
            width: auto;
            height: auto;
            object-fit: contain;
        }
        @media screen {
            body { background: #e5e7eb; padding: 10px; }
            .print-page { 
                height: auto;
                margin-bottom: 10px; 
                box-shadow: 0 2px 6px rgba(0,0,0,0.15);
                aspect-ratio: 8.5 / 11;
            }
        }
        @media print {
            @page { 
                margin: 0; 
                padding: 0;
                size: letter;
            }
            html, body { 
                background: #fff !important;
                width: 100% !important;
                height: 100% !important;
            }
            .print-page {
                width: 100vw;
                height: 100vh;
                page-break-after: always;
                page-break-inside: avoid;
                break-after: page;
                break-inside: avoid;
                margin: 0;
                padding: 0;
                box-shadow: none;
                border: none;
                overflow: hidden;
            }
            .print-page:last-of-type { 
                page-break-after: auto;
                break-after: auto;
            }
            .print-page img { 
                max-width: 100vw !important;
                max-height: 100vh !important;
                object-fit: contain !important;
            }
        }
    </style>
</head>
<body>
    ${pagesHTML}
    <script>
        // Auto-imprimir después de cargar todas las imágenes
        let imagesLoaded = 0;
        const images = document.querySelectorAll('img');
        const totalImages = images.length;
        
        if (totalImages === 0) {
            setTimeout(() => window.print(), 300);
        } else {
            images.forEach(img => {
                if (img.complete) {
                    imagesLoaded++;
                    if (imagesLoaded === totalImages) {
                        setTimeout(() => window.print(), 300);
                    }
                } else {
                    img.onload = img.onerror = () => {
                        imagesLoaded++;
                        if (imagesLoaded === totalImages) {
                            setTimeout(() => window.print(), 300);
             }
         };
                }
            });
        }
    <\/script>
</body>
</html>`);

            printWindow.document.close();

            // Limpiar mensaje de estado después de un tiempo
            setTimeout(() => {
                if (statusDiv) statusDiv.innerHTML = '';
            }, 4000);
        }

        // Start
        loadPDF();
    </script>
</body>

</html>