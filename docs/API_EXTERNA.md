# API externa (servidor a servidor)

Permite que otra aplicación PHP (p. ej. "Visor Kino", en otro servidor) use la **búsqueda voraz**, el **PDF unificado** y el **resaltado** de KINO TRACE. Código: `api_externa.php` + `helpers/api_externa.php`. Chequeo: `php tests/api/chequeo_api_externa.php`.

## Conexión

- URL: `https://{cliente}.kino-trace.com/api_externa.php` o `https://kino-trace.com/api_externa.php`. **La clave define el cliente**; el subdominio da igual.
- Solo `POST` (JSON con `Content-Type: application/json`, o formulario). Sin cookies, sin CSRF y sin CORS: se llama desde el **servidor** del otro proyecto, nunca desde el navegador (la clave no debe llegar al navegador).
- Clave en la cabecera `Authorization: Bearer kt_...` (también vale `X-Api-Key: kt_...`).
- Las claves se crean en el panel admin (tarjeta del cliente, **🔑 API**) o con `php tools/api_clave.php crear <cliente> [etiqueta]`. Se muestran **una sola vez** (solo se guarda su hash). Para cambiarla: crear otra, actualizar la otra app y revocar la vieja.

## Acciones (`"action"`)

### `estado`: probar la clave

```bash
curl -s -X POST https://kino-trace.com/api_externa.php \
  -H "Authorization: Bearer kt_XXXX" -H "Content-Type: application/json" \
  -d '{"action":"estado"}'
# {"ok":true,"cliente":"alfa","nombre":"Cliente alfa"}
```

### `voraz`: mínimo de documentos que cubre los códigos

`codigos`: arreglo, o texto con un código por línea (en el texto se toma la primera columna de cada línea). Máximo 500.

```bash
curl -s -X POST https://kino-trace.com/api_externa.php \
  -H "Authorization: Bearer kt_XXXX" -H "Content-Type: application/json" \
  -d '{"action":"voraz","codigos":["COD-777","ALFA-222","NOEXISTE-5"]}'
```
```json
{"ok":true,
 "documentos":[
  {"id":2,"tipo":"manifiesto","numero":"MAN-A2","fecha":"2026-01-01","proveedor":null,
   "codigos":["ALFA-222"],"tiene_pdf":true,
   "pdf_url":"https://kino-trace.com/pdf.php?r=...&e=...&s=..."},
  {"id":3,"tipo":"declaracion","numero":"DEC-SINPDF","fecha":"2025-01-01","proveedor":null,
   "codigos":["SINPDF-9"],"tiene_pdf":false,"pdf_url":null}],
 "no_encontrados":["NOEXISTE-5"]}
```

`codigos` de cada documento = los códigos (como están guardados) que ese documento cubre. Nunca se devuelve la ruta del archivo. Lo que no dio ningún documento queda anotado en "búsquedas sin resultado" del cliente con origen `api`.

### `unificado`: un solo PDF con las hojas necesarias + cajas de resaltado

Misma entrada que `voraz`. Une solo las hojas que hacen falta (cada código en una hoja) y calcula, para cada hoja del PDF resultante, dónde está cada código (mismas reglas del resaltador: sin mayúsculas ni separadores, con bordes, sin el "-N" final y sin la letra final).

```json
{"ok":true,
 "pdf_url":"https://kino-trace.com/pdf.php?r=...&e=...&s=...",
 "paginas":2, "hojas_originales":3, "hojas_omitidas":1,
 "sin_cubrir":["NOEXISTE-5"],
 "documentos":[{"id":1,"numero":"MAN-A1","tipo":"manifiesto"},{"id":2,"numero":"MAN-A2","tipo":"manifiesto"}],
 "resaltado_completo":true,
 "resaltado":[
  {"pagina":1,"ancho":595.276,"alto":841.89,
   "cajas":[{"codigo":"COD-777","x":31.19,"y":68.45,"w":42.23,"h":9.25},
            {"codigo":"ALFA-111","x":83.98,"y":68.45,"w":45.02,"h":9.25}]},
  {"pagina":2,"ancho":595.276,"alto":841.89,"cajas":[{"codigo":"ALFA-222","x":31.19,"y":68.45,"w":45.02,"h":9.25}]}]}
```

- `pagina` empieza en 1. `ancho`/`alto` es el tamaño de la hoja **en la misma unidad que las cajas**: puntos PDF (1/72 pulgada) en hojas con texto; píxeles de la imagen en hojas escaneadas (OCR). El origen es la **esquina superior izquierda** y `y` crece hacia abajo.
- Una caja puede traer `via` (se encontró el código sin su "-N" o letra final; `via` dice con qué texto) y `otro` (en el PDF figura como otro ítem, p. ej. `-2`). Dibújelas con borde punteado o color distinto si quiere.
- Sin documentos con PDF: `{"ok":true,"pdf_url":null,"paginas":0,...}`. `sin_cubrir` = códigos que no están en ningún documento u hoja.
- Si el OCR de hojas escaneadas tarda más de 25 s, `resaltado_completo` es `false` y las hojas finales vienen sin cajas.

## Dibujar las cajas sobre PDF.js

Las cajas se convierten con la **proporción** `x / ancho`, así sirve para puntos y para píxeles:

```js
// page = await pdf.getPage(p.pagina); viewport = page.getViewport({ scale });
// canvas dibujado con viewport.width/height (tamaño CSS); capa = div position:relative sobre el canvas
for (const c of p.cajas) {
  const d = document.createElement('div');
  d.style.cssText = 'position:absolute;background:rgba(255,235,0,.4);pointer-events:none;'
    + `left:${c.x / p.ancho * viewport.width}px;top:${c.y / p.alto * viewport.height}px;`
    + `width:${c.w / p.ancho * viewport.width}px;height:${c.h / p.alto * viewport.height}px;`;
  capa.appendChild(d);
}
```

## Ejemplo en PHP (cURL)

```php
function kt_api(string $accion, array $datos = []): array {
    $ch = curl_init('https://kino-trace.com/api_externa.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('KINO_API_KEY'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['action' => $accion] + $datos),
    ]);
    $r = json_decode((string) curl_exec($ch), true) ?: ['ok' => false, 'error' => 'sin respuesta'];
    $r['http'] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $r;
}
$r = kt_api('unificado', ['codigos' => ['COD-777', 'ALFA-222']]);
if ($r['ok']) { /* $r['pdf_url'], $r['resaltado'] */ }
```

## Enlaces de PDF

`pdf_url` es un enlace **firmado y absoluto** que no necesita clave ni sesión: sirve para abrirlo en el visor PDF.js del navegador (admite rangos). **Vence a la hora o poco después (entre 1 y 2 h)**; pida de nuevo `voraz`/`unificado` cuando venza (responde 410). Los PDFs unificados se borran del servidor a las 2 h.

## Límites y errores

- 60 peticiones por minuto por clave; `unificado` además 10 por minuto. Máximo 500 códigos (hasta 100 caracteres cada uno) por petición.
- Todos los errores son JSON `{"ok":false,"error":"..."}`:

| HTTP | Cuándo |
|---|---|
| 400 | JSON inválido, acción desconocida, sin códigos o más de 500 |
| 401 | Clave faltante, inválida, revocada o cliente desactivado (`WWW-Authenticate: Bearer`) |
| 405 | No es POST |
| 429 | Límite superado: cabecera `Retry-After` y `retry_after` (segundos) |
| 500 | Error interno (sin detalles; queda en el log del servidor) |
